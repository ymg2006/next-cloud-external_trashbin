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
                        $storage->acquireLock($key, $type, $this->provider);
                        $held[$key] = $type;
                    }
                } catch (LockedException $e) {
                    if ($retries >= 2) {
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
                    throw $failure;
                }
            }
            usleep(50000 << $retries);
        }
    }
}
