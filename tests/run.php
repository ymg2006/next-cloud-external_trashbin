<?php

declare(strict_types=1);

require __DIR__ . '/stubs.php';

require dirname(__DIR__) . '/lib/Storage/ExternalMount.php';
require dirname(__DIR__) . '/lib/Db/TrashRecord.php';
require dirname(__DIR__) . '/lib/Wrapper/ExternalRecycleWrapper.php';
require dirname(__DIR__) . '/lib/RecycleManager.php';
require dirname(__DIR__) . '/lib/Storage/RecycleLocks.php';
require dirname(__DIR__) . '/lib/Trash/ExternalTrashBackend.php';

use ExternalTrashbinTest\FakeLockingProvider;
use ExternalTrashbinTest\FakeLogger;
use ExternalTrashbinTest\FakeMount;
use ExternalTrashbinTest\FakeMountManager;
use ExternalTrashbinTest\FakeRootFolder;
use ExternalTrashbinTest\FakeStorage;
use ExternalTrashbinTest\FakeUserSession;
use OCA\External_Trashbin\Db\TrashRecord;
use OCA\External_Trashbin\Db\TrashRecordMapper;
use OCA\External_Trashbin\Trash\ExternalTrashBackend;
use OCP\Files\GenericFileException;

function check($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function recordFor(string $path = '.recycle/123/Documents/example.jpg', string $mount = '/farid/files/Files', string $storageId = 'storage-1', string $original = 'Documents/example.jpg'): TrashRecord {
    $record = new TrashRecord();
    $record->setId(17);
    $record->setUserId('farid');
    $record->setMountPoint($mount);
    $record->setStorageId($storageId);
    $record->setOriginalPath($original);
    $record->setOriginalLocation('/Files/Documents');
    $record->setRecyclePath($path);
    $record->setTrashName(basename($original) . '.d123');
    $record->setDeletedAt(123);
    return $record;
}

function harness($storage = null) {
    $storage = $storage ?: new FakeStorage();
    $mount = new FakeMount($storage);
    $mountManager = new FakeMountManager($mount, $storage);
    $root = new FakeRootFolder($mountManager);
    $mapper = new TrashRecordMapper();
    $locks = new FakeLockingProvider();
    $logger = new FakeLogger();
    $userManager = new class implements \OCP\IUserManager {};
    $userSession = new FakeUserSession();
    $request = new class implements \OCP\IRequest { public function getMethod(): string { return 'DELETE'; } };
    $backend = new ExternalTrashBackend($mapper, $root, $userManager, $logger, $mountManager, $locks, $userSession, $request);
    return array($backend, $mapper, $storage, $mountManager, $locks, $logger, $root, $userSession);
}

function removeRecord($backend, $mapper, TrashRecord $record): void {
    $mapper->records[$record->getTrashName()] = $record;
    $backend->removeRecord($record);
}

function expectFailure(array $fixture, TrashRecord $record, string $category): void {
    [$backend, $mapper, $storage, , , $logger] = $fixture;
    try {
        removeRecord($backend, $mapper, $record);
    } catch (GenericFileException $e) {
        $context = end($logger->entries)[2];
        check($context['category'] === $category, json_encode($context));
        check($mapper->deleted === [] && $storage->held === [], 'Lost metadata or leaked lock');
        check($storage->removedCachePaths === [], 'Premature cache cleanup');
        return;
    }
    throw new RuntimeException("Expected $category failure");
}

$tests = [
    'file, direct exclusive lock and idempotent second request' => function () {
        [$backend, $mapper, $storage] = harness();
        $record = recordFor();
        $path = $record->getRecyclePath();
        check(is_file($storage->getSourcePath($path)), 'Missing fixture');
        removeRecord($backend, $mapper, $record);
        check(!file_exists($storage->getSourcePath($path)), 'File survived');
        check($storage->removedCachePaths === [$path] && $storage->removedUpdaterPaths === [$path], 'Missing cache update');
        $locks = array_values(array_filter($storage->lockCalls, fn($event) => $event[1] === $path));
        check($locks === [['lock', $path, 2], ['unlock', $path, 2]], 'Unexpected target lock or upgrade');
        $storage->files[$path] = true;
        $backend->removeRecord($record);
        check($mapper->deleted === [17] && $storage->file_exists($path) && !$storage->held, 'Stale request deleted replacement');
    },
    'recursive directory and descendant cache removal' => function () {
        $path = '.recycle/123/photos';
        $child = "$path/nested/b.jpg";
        [$backend, $mapper, $storage] = harness(new FakeStorage(["$path/a.jpg", $child, "$path-other/c"]));
        removeRecord($backend, $mapper, recordFor($path, original: 'photos'));
        check(!is_dir($storage->getSourcePath($path)) && !$storage->cache->inCache($child), 'Directory survived');
        check($storage->file_exists("$path-other/c") && $mapper->deleted === [17] && !$storage->held, 'Incorrect subtree or lock leak');
    },
    'failure, refusal, false success, permission, outage and cache failure' => function () {
        foreach (['failDelete' => true, 'refuse' => true, 'noOp' => true, 'deletable' => false, 'unavailable' => true, 'failCache' => true] as $property => $value) {
            $fixture = harness();
            $storage = $fixture[2];
            $storage->$property = $value;
            expectFailure($fixture, recordFor(), match ($property) {
                'deletable' => 'permission', 'failCache' => 'cache', default => 'storage',
            });
            check($storage->file_exists(recordFor()->getRecyclePath()) === ($property !== 'failCache'), $property);
            if ($property === 'failCache') {
                $storage->failCache = false;
                $fixture[0]->removeRecord(recordFor());
                check($fixture[1]->deleted === [17], 'Cache retry failed');
            }
        }
    },
    'partial acquisition and temporary contention' => function () {
        [$backend, $mapper, $storage] = harness();
        $storage->failOnLockCall = 3;
        removeRecord($backend, $mapper, recordFor());
        check(array_slice($storage->lockCalls, 3, 2) === [['unlock', '.recycle', 1], ['unlock', '', 1]], 'Partial lock unwind failed');
        check($mapper->deleted === [17] && !$storage->held, 'Retry failed');
    },
    'reader outlives the original retry window' => function () {
        [$backend, $mapper, $storage] = harness();
        $storage->busyAttempts = 4;
        removeRecord($backend, $mapper, recordFor());
        check($mapper->deleted === [17] && !$storage->held, 'Transient reader blocked purge');
        check(count($storage->removedUpdaterPaths) === 1, 'Mutation repeated');
    },
    'other reader retained after six failed attempts' => function () {
        $fixture = harness();
        $fixture[2]->blockExclusive = true;
        expectFailure($fixture, recordFor(), 'locked');
        $target = array_filter($fixture[2]->lockCalls, fn($event) => $event[2] === 2);
        check(count($target) === 6 && array_unique(array_column($target, 0)) === ['lock'], 'Unexpected retries or foreign unlock');
        [$level, , $context] = end($fixture[5]->entries);
        check($level === 'error' && $context['retryCount'] === 5, 'Missing level 3 lock diagnostic');
        check($context['lockScope'] === 'payload' && $context['existingLock'] === '1 shared locks', 'Missing conflict details');
    },
    'invalid roots, traversal and mismatched paths' => function () {
        foreach (['', '..', '../secret', 'a//b', 'a/./b', '/absolute', 'x\\..\\secret', '.recycle/a', "a\0b"] as $original) {
            expectFailure(harness(), recordFor('.recycle/123/' . $original, original: $original), 'invalid_path');
        }
        foreach (['.recycle', '.recycle/123', '.recycle/999/Documents/example.jpg', 'Documents/example.jpg'] as $path) {
            expectFailure(harness(), recordFor($path), 'invalid_path');
        }
    },
    'storage identity, user isolation and internal mounts' => function () {
        expectFailure(harness(), recordFor(storageId: 'other'), 'mount');
        $fixture = harness();
        $fixture[3]->mount->type = 'home';
        expectFailure($fixture, recordFor(), 'mount');
        check(!$fixture[2]->lockCalls, 'Internal mount touched');
        $fixture = harness();
        $fixture[7]->user = new class implements \OCP\IUser { public function getUID() { return 'other'; } };
        expectFailure($fixture, recordFor(), 'permission');
    },
    'confirmed Local absence and ambiguous remote absence' => function () {
        [$backend, $mapper] = harness(new FakeStorage([]));
        removeRecord($backend, $mapper, recordFor());
        check($mapper->deleted === [17], 'Stale record retained');
        $fixture = harness(new FakeStorage([]));
        $fixture[2]->localStorage = false;
        expectFailure($fixture, recordFor(), 'storage');
    },
];

$failed = 0;
foreach ($tests as $label => $test) {
    try {
        $test();
        echo "PASS: $label\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "FAIL: $label: $e\n");
    }
}
exit($failed === 0 ? 0 : 1);
