<?php

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\External_Trashbin\Storage;

use OCP\Files\Storage\ILockingStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

final class RecycleLocks {
    // Allow time for short-lived readers without replaying the operation.
    private const RETRY_DELAYS_US = [50000, 100000, 200000, 400000, 800000];

    private ?string $blockedOn = null;

    public function blockedOn(): ?string {
        return $this->blockedOn;
    }

    public function __construct(private ILockingProvider $provider) {
    }

    /** Retry acquisition only. Never replay a mutation or a failed unlock. */
    public function run(ILockingStorage $storage, string $path, callable $operation, int &$retries): void {
        $locks = ['' => ILockingProvider::LOCK_SHARED];
        $parent = '';
        $parts = explode('/', $path);
        array_pop($parts);
        foreach ($parts as $part) {
            $parent = $parent === '' ? $part : $parent . '/' . $part;
            $locks[$parent] = ILockingProvider::LOCK_SHARED;
        }
        $locks[$path] = ILockingProvider::LOCK_EXCLUSIVE;

        for ($retries = 0; ; $retries++) {
            $held = [];
            try {
                try {
                    foreach ($locks as $key => $type) {
                        $this->blockedOn = $key === $path ? 'payload' : ($key === '' ? 'mount_root' : 'ancestor');
                        $storage->acquireLock($key, $type, $this->provider);
                        $this->blockedOn = null;
                        $held[$key] = $type;
                    }
                } catch (LockedException $e) {
                    if (!isset(self::RETRY_DELAYS_US[$retries])) {
                        throw $e;
                    }
                }
                if (isset($held[$path])) {
                    $operation();
                    return;
                }
            } finally {
                $failure = null;
                foreach (array_reverse($held, true) as $key => $type) {
                    try {
                        $storage->releaseLock($key, $type, $this->provider);
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    }
                }
                if ($failure !== null) {
                    $this->blockedOn = 'release';
                    throw $failure;
                }
            }
            usleep(self::RETRY_DELAYS_US[$retries]);
        }
    }
}
