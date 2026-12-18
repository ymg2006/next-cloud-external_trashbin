<?php

/**
 * SPDX-FileCopyrightText: 2026 Manuel Buchner and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\External_Trashbin;

use OC\Files\Storage\Local;
use OCA\External_Trashbin\Wrapper\ExternalRecycleWrapper;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use Psr\Log\LoggerInterface;

final class RecycleManager {
    public const RECYCLE_ROOT = '.recycle';

    public function __construct(
        private IStorage $storage,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Move an item into a timestamp-specific directory while preserving the
     * original basename exactly.
     *
     * Example:
     *   source: reports/annual.pdf
     *   target: .recycle/1785182216/reports/annual.pdf
     *
     * @return array{path: string, deletedAt: int}|null Exact destination and
     * adjusted deletion timestamp, or null when the move failed.
     */
    public function moveToRecycle(string $sourcePath, int $deletedAt): ?array {
        $sourcePath = ltrim($sourcePath, '/');
        self::validateOriginal($sourcePath);
        if (!$this->storage->isDeletable($sourcePath)) {
            throw new NotPermittedException();
        }
        [$destination, $deletedAt] = $this->findAvailableDestination($sourcePath, $deletedAt);

        $this->checkLocalPath($destination);
        if (!$this->ensureDirForPath($destination)) {
            $this->logger->error('Failed to create external recycle directory', [
                'app' => 'external_trashbin',
                'destination' => $destination,
            ]);
            return null;
        }

        try {
            if ($this->storage->rename($sourcePath, $destination)) {
                return ['path' => $destination, 'deletedAt' => $deletedAt];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('External recycle rename failed; trying copy/delete', [
                'app' => 'external_trashbin',
                'source' => $sourcePath,
                'destination' => $destination,
                'exceptionClass' => $e::class,
            ]);
        }

        // File-only fallback. Directory copies are intentionally not attempted recursively.
        try {
            if (!$this->storage->is_dir($sourcePath) && $this->storage->copy($sourcePath, $destination)) {
                $direct = ExternalRecycleWrapper::withoutTrash($this->storage);
                if ($direct->unlink($sourcePath)) {
                    return ['path' => $destination, 'deletedAt' => $deletedAt];
                }
                if ($this->storage->file_exists($sourcePath)) {
                    $direct->unlink($destination);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('External recycle copy/delete fallback failed', [
                'app' => 'external_trashbin',
                'source' => $sourcePath,
                'destination' => $destination,
                'exceptionClass' => $e::class,
            ]);
        }

        return null;
    }

    public function restore(string $recyclePath, string $originalPath): bool {
        if (!$this->ensureDirForPath($originalPath)) {
            return false;
        }

        try {
            return $this->storage->rename($recyclePath, $originalPath);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to roll external recycle item back', [
                'app' => 'external_trashbin',
                'recyclePath' => $recyclePath,
                'originalPath' => $originalPath,
                'exceptionClass' => $e::class,
            ]);
            return false;
        }
    }

    public function isInRecycle(string $path): bool {
        $path = ltrim($path, '/');
        return $path === self::RECYCLE_ROOT || str_starts_with($path, self::RECYCLE_ROOT . '/');
    }

    public static function validateOriginal(string $path): void {
        if (strcasecmp(explode('/', $path, 2)[0], self::RECYCLE_ROOT) === 0
            || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new \InvalidArgumentException('Invalid external trash path');
        }
        foreach (explode('/', $path) as $component) {
            if (rtrim($component, '. ') === '') {
                throw new \InvalidArgumentException('Invalid external trash component');
            }
        }
    }

    /** Refuse links to other locations even within the same Local mount. */
    public function checkLocalPath(string $path): void {
        if (!$this->storage->instanceOfStorage(Local::class)) {
            return;
        }
        $prefix = '';
        foreach (explode('/', $path) as $part) {
            $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
            if (is_link($this->storage->getSourcePath($prefix))) {
                throw new NotPermittedException();
            }
        }
    }

    /** Called with an exclusive lock on a validated record path. */
    public function purge(string $path): void {
        if (!preg_match('~^\.recycle/[1-9][0-9]*/(.+)\z~s', $path, $parts)) {
            throw new \InvalidArgumentException('Invalid purge path');
        }
        self::validateOriginal($parts[1]);
        if (!$this->storage->test()) {
            throw new \RuntimeException('External storage unavailable');
        }
        $this->checkLocalPath($path);
        if (!$this->storage->file_exists($path)) {
            $this->confirmLocalAbsence($path);
            return;
        }
        if (!$this->storage->isDeletable($path)) {
            throw new NotPermittedException();
        }
        $direct = ExternalRecycleWrapper::withoutTrash($this->storage);
        $removed = match ($this->storage->filetype($path)) {
            'file' => $direct->unlink($path),
            'dir' => $direct->rmdir($path),
            default => false,
        };
        if (!$removed || $this->storage->file_exists($path)
            || ($this->storage->instanceOfStorage(Local::class) && file_exists($this->storage->getSourcePath($path)))) {
            throw new \RuntimeException('Deletion was not confirmed');
        }
    }

    private function confirmLocalAbsence(string $path): void {
        // SMB maps forbidden to false and can filter ACL-hidden names from
        // listings. Neither observation proves remote absence.
        $parent = dirname($path);
        if (!$this->storage->instanceOfStorage(Local::class)
            || file_exists($this->storage->getSourcePath($path))
            || !$this->storage->is_dir($parent) || !$this->storage->isReadable($parent)) {
            throw new \RuntimeException('Cannot confirm physical absence');
        }
        $directory = $this->storage->opendir($parent);
        if (!is_resource($directory)) {
            throw new \RuntimeException('Cannot list recycle parent');
        }
        try {
            while (($name = readdir($directory)) !== false) {
                if ($name === basename($path)) {
                    throw new \RuntimeException('Recycle entry still present');
                }
            }
        } finally {
            closedir($directory);
        }
    }

    public static function getRecyclePath(string $sourcePath, int $deletedAt): string {
        $sourcePath = ltrim($sourcePath, '/');
        return self::RECYCLE_ROOT . '/' . $deletedAt . '/' . $sourcePath;
    }

    /** @return array{string, int} */
    private function findAvailableDestination(string $sourcePath, int $deletedAt): array {
        for ($attempt = 0; $attempt < 10000; $attempt++, $deletedAt++) {
            $candidate = self::getRecyclePath($sourcePath, $deletedAt);
            if (!$this->storage->file_exists($candidate)) {
                return [$candidate, $deletedAt];
            }
        }

        throw new \RuntimeException('Unable to allocate a unique external trash timestamp');
    }

    private function ensureDirForPath(string $filePath): bool {
        $directory = dirname(ltrim($filePath, '/'));
        if ($directory === '.' || $directory === '') {
            return true;
        }

        $current = '';
        foreach (explode('/', $directory) as $part) {
            if ($part === '') {
                continue;
            }
            $current = $current === '' ? $part : $current . '/' . $part;
            if (!$this->storage->is_dir($current) && !$this->storage->mkdir($current)) {
                return false;
            }
        }

        return true;
    }
}
