<?php

/**
 * SPDX-FileCopyrightText: 2026 Manuel Buchner and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\External_Trashbin\Trash;

use OC\Files\FileInfo as CachedFileInfo;
use OCA\External_Trashbin\Db\TrashRecord;
use OCA\External_Trashbin\Db\TrashRecordMapper;
use OCA\External_Trashbin\RecycleManager;
use OCA\External_Trashbin\Storage\ExternalMount;
use OCA\External_Trashbin\Storage\RecycleLocks;
use OCA\Files_Trashbin\Trash\ITrashBackend;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

final class ExternalTrashBackend implements ITrashBackend {
    public function __construct(
        private TrashRecordMapper $mapper,
        private IRootFolder $rootFolder,
        private IUserManager $userManager,
        private LoggerInterface $logger,
        private IMountManager $mountManager,
        private ILockingProvider $lockingProvider,
        private IUserSession $userSession,
        private IRequest $request,
    ) {
    }

    /** @return ITrashItem[] */
    public function listTrashRoot(IUser $user): array {
        $items = [];
        foreach ($this->mapper->findForUser($user->getUID()) as $record) {
            try {
                $items[] = $this->makeTrashItem($record, $user);
            } catch (\Throwable $e) {
                // Keep the DB row. A temporarily unavailable network mount should reappear later.
                $this->logger->debug('External trash item is currently unavailable', [
                    'app' => 'external_trashbin',
                    'recordId' => $record->getId(),
                    'mountId' => hash('sha256', $record->getMountPoint()),
                    'exceptionClass' => $e::class,
                ]);
            }
        }

        return $items;
    }

    public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
        try {
            $record = $this->findRecordForDavName($user->getUID(), $name);
            $info = $this->request->getMethod() === 'DELETE' ? $this->cachedDeleteInfo($record) : null;
            return $this->makeTrashItem($record, $user, $info);
        } catch (DoesNotExistException) {
            return null;
        } catch (\Throwable $e) {
            $this->logger->debug('Requested external trash item is unavailable', [
                'app' => 'external_trashbin',
                'recordId' => isset($record) ? $record->getId() : null,
                'exceptionClass' => $e::class,
            ]);
            return null;
        }
    }

    public function listTrashFolder(ITrashItem $folder): array {
        // Folder contents remain inside the external resource, but are restored/deleted as one item.
        return [];
    }

    public function restoreItem(ITrashItem $item): void {
        $this->mutate($this->requireExternalItem($item)->getRecord(), true);
    }

    public function removeItem(ITrashItem $item): void {
        $this->removeRecord($this->requireExternalItem($item)->getRecord());
    }

    /** Single purge path for DAV, bulk removal and expiry. */
    public function removeRecord(TrashRecord $record): void {
        $this->mutate($record, false);
    }

    private function mutate(TrashRecord $record, bool $restore): void {
        $locks = new RecycleLocks($this->lockingProvider);
        $retries = 0;
        $stage = 'mount';
        try {
            $storage = $this->resolveStorage($record);
            $path = $record->getRecyclePath();
            $stage = 'lock';
            $locks->run($storage, $path, function () use (
                $storage, $path, $record, $restore, &$stage
            ): void {
                $stage = 'metadata';
                // A waiting request must never delete a replacement at a reused path.
                try {
                    $current = $this->mapper->findForUserByTrashName($record->getUserId(), $record->getTrashName());
                } catch (DoesNotExistException $e) {
                    if ($restore) {
                        throw $e;
                    }
                    return;
                }
                if ($current->getId() !== $record->getId()
                    || $current->getRecyclePath() !== $path
                    || $current->getStorageId() !== $record->getStorageId()
                    || $current->getMountPoint() !== $record->getMountPoint()) {
                    throw new \RuntimeException('Trash record changed');
                }
                $manager = new RecycleManager($storage, $this->logger);
                $stage = 'storage';
                if ($restore) {
                    $manager->checkLocalPath($path);
                    $target = $this->getRestoreTarget($storage, $record);
                    $manager->checkLocalPath($target);
                    if (!$storage->isDeletable($path) || !$manager->restore($path, $target)) {
                        throw new NotPermittedException();
                    }
                    $this->refreshCacheAfterRestore($storage, $path, $target, $record);
                } else {
                    $manager->purge($path);
                    $stage = 'cache';
                    $storage->getUpdater()->remove($path);
                    if ($storage->getCache()->inCache($path)) {
                        $storage->getCache()->remove($path);
                        $storage->getUpdater()->propagate($path, time());
                    }
                }
                $stage = 'metadata';
                $this->mapper->delete($current);
                $stage = 'unlock';
            }, $retries);
        } catch (\Throwable $e) {
            $category = match (true) {
                $e instanceof LockedException => 'locked',
                $e instanceof \OCP\Files\StorageNotAvailableException => 'unavailable',
                $e instanceof \OCP\Files\ForbiddenException,
                $e instanceof NotPermittedException => 'permission',
                $e instanceof \InvalidArgumentException => 'invalid_path',
                default => $stage,
            };
            $existing = $e instanceof LockedException ? $e->getExistingLock() : null;
            // A provider can supply arbitrary text. Only log known lock states.
            $context = [
                'app' => 'external_trashbin',
                'operation' => $restore ? 'restore' : 'purge',
                'recordId' => $record->getId(),
                'mountId' => hash('sha256', $record->getMountPoint()),
                'category' => $category,
                'stage' => $stage,
                'lockScope' => $locks->blockedOn(),
                'existingLock' => preg_match('/^(exclusive|none|[0-9]+ shared locks?)\z/', $existing ?? '') ? $existing : null,
                'lockProvider' => $this->lockingProvider::class,
                'retryCount' => $retries,
                'exceptionClass' => $e::class,
            ];
            if ($e instanceof LockedException) {
                $this->logger->error('External trash operation failed', $context);
            } else {
                $this->logger->warning('External trash operation failed', $context);
            }
            throw new GenericFileException(match ($category) {
                'locked' => 'External trash item is locked. Retry after the other operation finishes.',
                'permission' => 'Access to this external trash item was denied.',
                'unavailable', 'mount' => 'The external mount is unavailable or has changed.',
                'cache', 'metadata' => 'Could not synchronize external trash metadata. Refresh and retry.',
                default => 'External trash operation failed. Check storage availability and permissions.',
            });
        }
    }

    public function moveToTrash(IStorage $storage, string $internalPath): bool {
        // Move interception is handled by MoveToTrashEvent so only external mounts are affected.
        return false;
    }

    public function getTrashNodeById(IUser $user, int $fileId): ?Node {
        foreach ($this->listTrashRoot($user) as $item) {
            if ($item->getId() === $fileId) {
                try {
                    return $this->getSourceNode($this->requireExternalItem($item)->getRecord());
                } catch (\Throwable) {
                    return null;
                }
            }
        }
        return null;
    }

    /**
     * Sabre needs file information to route a single DELETE. Reuse an existing
     * cache entry without running View watchers or scanning the hidden tree.
     * mutate() independently revalidates the mount, row and physical permissions.
     */
    private function cachedDeleteInfo(TrashRecord $record): ?CachedFileInfo {
        $storage = $this->resolveStorage($record);
        $path = $record->getRecyclePath();
        $entry = $storage->getCache()->get($path);
        if (!$entry instanceof ICacheEntry || $entry->getPath() !== $path) {
            return null;
        }
        $fullPath = rtrim($record->getMountPoint(), '/') . '/' . $path;
        $mount = $this->mountManager->find($fullPath);
        if (!$mount || $mount->getStorage() !== $storage) {
            throw new NotPermittedException();
        }
        $owner = $storage->getOwner($path);
        return new CachedFileInfo($fullPath, $storage, $path, $entry, $mount,
            is_string($owner) ? $this->userManager->get($owner) : null);
    }

    private function makeTrashItem(TrashRecord $record, IUser $user, ?CachedFileInfo $info = null): ExternalTrashItem {
        $info ??= $this->getSourceNode($record);
        $deletedBy = $record->getDeletedBy() !== null
            ? $this->userManager->get($record->getDeletedBy())
            : null;

        return new ExternalTrashItem(
            $record,
            $this,
            $record->getOriginalLocation(),
            $record->getDeletedAt(),
            '/' . $record->getTrashName(),
            $info,
            $user,
            $deletedBy,
        );
    }


    private function findRecordForDavName(string $userId, string $name): TrashRecord {
        try {
            return $this->mapper->findForUserByTrashName($userId, $name);
        } catch (DoesNotExistException) {
            // Continue with the DAV form: <original-name>.d<deleted-time>.
        }

        if (!preg_match('/^(.*)\.d(\d+)$/', $name, $matches)) {
            throw new DoesNotExistException('External trash item not found');
        }

        $requestedBaseName = $matches[1];
        $deletedAt = (int)$matches[2];
        foreach ($this->mapper->findForUserByDeletedAt($userId, $deletedAt) as $record) {
            $originalBaseName = basename($record->getOriginalPath());
            if ($originalBaseName === $requestedBaseName || $record->getTrashName() === $requestedBaseName) {
                return $record;
            }
        }

        throw new DoesNotExistException('External trash item not found');
    }

    private function resolveStorage(TrashRecord $record): IStorage {
        $uid = $record->getUserId();
        $actor = $this->userSession->getUser();
        if ($actor !== null && $actor->getUID() !== $uid) {
            throw new NotPermittedException();
        }
        $original = $record->getOriginalPath();
        RecycleManager::validateOriginal($original);
        $path = $record->getRecyclePath();
        if ($record->getDeletedAt() <= 0
            || $path !== RecycleManager::getRecyclePath($original, $record->getDeletedAt())) {
            throw new \InvalidArgumentException('Invalid recycle location');
        }
        $root = rtrim($this->rootFolder->getUserFolder($uid)->getPath(), '/') . '/';
        $base = rtrim($record->getMountPoint(), '/');
        if (!str_starts_with($base, $root)) {
            throw new NotPermittedException();
        }
        RecycleManager::validateOriginal(substr($base, strlen($root)));
        $fullPath = $base . '/' . $path;
        $mount = $this->mountManager->find($fullPath);
        if (!$mount || !ExternalMount::isSupported($mount->getMountType())
            || rtrim($mount->getMountPoint(), '/') !== $base
            || $mount->getInternalPath($fullPath) !== $path
            || $this->mountManager->findIn($fullPath) !== []) {
            throw new \RuntimeException('External mount changed');
        }
        $storage = $mount->getStorage();
        if (!$storage instanceof ILockingStorage || $record->getStorageId() === ''
            || $record->getStorageId() !== (string)$storage->getId()) {
            throw new \RuntimeException('External storage changed or unavailable');
        }
        return $storage;
    }

    private function getSourceNode(TrashRecord $record): Node {
        $storage = $this->resolveStorage($record);
        $path = $record->getRecyclePath();
        (new RecycleManager($storage, $this->logger))->checkLocalPath($path);
        $node = $this->rootFolder->get(rtrim($record->getMountPoint(), '/') . '/' . $path);
        if ($node->getStorage()->getId() !== $storage->getId() || $node->getInternalPath() !== $path) {
            throw new NotPermittedException();
        }
        return $node;
    }

    private function requireExternalItem(ITrashItem $item): ExternalTrashItem {
        if (!$item instanceof ExternalTrashItem || $item->getUser()->getUID() !== $item->getRecord()->getUserId()) {
            throw new \LogicException('A foreign trash item was passed to the external trash backend');
        }
        return $item;
    }

    private function getRestoreTarget(IStorage $storage, TrashRecord $record): string {
        $target = ltrim($record->getOriginalPath(), '/');
        $parent = dirname($target);

        // If the original directory was removed while the item was in trash,
        // restore it to the root of the same external storage instead.
        if ($parent !== '.' && $parent !== '' && !$storage->is_dir($parent)) {
            $target = basename($target);
        }

        return $this->uniqueRestoreTarget($storage, $target);
    }

    private function uniqueRestoreTarget(IStorage $storage, string $target): string {
        if (!$storage->file_exists($target)) {
            return $target;
        }

        $info = pathinfo($target);
        $directory = ($info['dirname'] ?? '.') === '.' ? '' : $info['dirname'] . '/';
        $filename = $info['filename'] ?? basename($target);
        $extension = isset($info['extension']) ? '.' . $info['extension'] : '';

        for ($i = 1; $i <= 1000; $i++) {
            $candidate = $directory . $filename . ' (' . $i . ')' . $extension;
            if (!$storage->file_exists($candidate)) {
                return $candidate;
            }
        }

        return $directory . $filename . ' (' . bin2hex(random_bytes(4)) . ')' . $extension;
    }

    private function refreshCacheAfterRestore(
        IStorage $storage,
        string $recyclePath,
        string $targetPath,
        TrashRecord $record,
    ): void {
        try {
            $cache = $storage->getCache();

            // Remove stale source and target entries before scanning the real
            // restored object. Removing a folder entry also clears descendants.
            if ($cache->inCache($recyclePath)) {
                $cache->remove($recyclePath);
            }
            if ($cache->inCache($targetPath)) {
                $cache->remove($targetPath);
            }

            $storage->getScanner()->scan(
                $targetPath,
                \OC\Files\Cache\Scanner::SCAN_RECURSIVE,
            );
            $storage->getUpdater()->propagate($recyclePath, time());
            $storage->getUpdater()->propagate($targetPath, time());
        } catch (\Throwable $e) {
            // The network rename has already succeeded. A cache refresh failure
            // must not turn a successful restore into a DAV 404. External
            // storage browsing or files:scan can rebuild the cache later.
            $this->logger->warning('External trash item restored, but cache refresh failed', [
                'app' => 'external_trashbin',
                'recordId' => $record->getId(),
                'recyclePath' => $recyclePath,
                'targetPath' => $targetPath,
                'exceptionClass' => $e::class,
            ]);
        }
    }

}
