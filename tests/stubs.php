<?php

declare(strict_types=1);

/* Minimal Nextcloud API doubles for the standalone regression suite. */
namespace OCP\AppFramework\Db {
    class Entity {
        protected $id = 0;
        public function addType($name, $type): void {}
        public function __call($method, $arguments) {
            if (strpos($method, 'get') === 0) {
                $property = lcfirst(substr($method, 3));
                return $this->$property ?? null;
            }
            if (strpos($method, 'set') === 0) {
                $property = lcfirst(substr($method, 3));
                $this->$property = $arguments[0];
                return null;
            }
            throw new \BadMethodCallException($method);
        }
    }
    class DoesNotExistException extends \RuntimeException {}
}

namespace OCP\Files {
    interface IRootFolder { public function getUserFolder($uid); }
    interface Node {}
    class GenericFileException extends \RuntimeException {}
    class NotFoundException extends \RuntimeException {}
    class NotPermittedException extends \RuntimeException {}
}

namespace OCP\Files\Storage {
    interface IStorage {}
    interface ILockingStorage extends IStorage {}
}

namespace OCP\Files\Mount {
    interface IMountManager {}
}

namespace OCP\Lock {
    class LockedException extends \RuntimeException {
        public function getExistingLock(): ?string { return '1 shared locks'; }
    }
    interface ILockingProvider {
        const LOCK_SHARED = 1;
        const LOCK_EXCLUSIVE = 2;
    }
}

namespace OCP {
    interface IUser { public function getUID(); }
    interface IUserManager {}
    interface IRequest { public function getMethod(): string; }
    interface IUserSession {}
}

namespace Psr\Log {
    interface LoggerInterface {
        public function debug($message, array $context = array());
        public function info($message, array $context = array());
        public function notice($message, array $context = array());
        public function warning($message, array $context = array());
        public function error($message, array $context = array());
    }
}

namespace OCA\Files_Trashbin\Trash {
    interface ITrashBackend {}
    interface ITrashItem {}
    class TrashItem implements ITrashItem {
        public function __construct(...$arguments) {}
    }
}

namespace OC\Files\Storage {
    class Local {}
}

namespace OC\Files\Storage\Wrapper {
    class Wrapper {
        protected $storage;
        public function getWrapperStorage() { return $this->storage; }
    }
}

namespace OCA\Files_Trashbin {
    class Storage {}
}

namespace OCA\External_Trashbin\Db {
    /* The mapper is deliberately an in-memory double, not a database mapper. */
    class TrashRecordMapper {
        public $deleted = array();
        public $records = array();
        public function delete($record): void {
            $this->deleted[] = $record->getId();
            unset($this->records[$record->getTrashName()]);
        }
        public function findForUserByTrashName($uid, $name) {
            if (isset($this->records[$name])) { return $this->records[$name]; }
            throw new \OCP\AppFramework\Db\DoesNotExistException();
        }
    }
}

namespace ExternalTrashbinTest {
    use OCP\Files\Node;
    use OCP\Files\IRootFolder;
    use OCP\Files\Mount\IMountManager;
    use OCP\Files\Storage\ILockingStorage;
    use OCP\Lock\ILockingProvider;
    use Psr\Log\LoggerInterface;

    class FakeLogger implements LoggerInterface {
        public $entries = array();
        public function debug($message, array $context = array()) { $this->entries[] = array('debug', $message, $context); }
        public function info($message, array $context = array()) { $this->entries[] = array('info', $message, $context); }
        public function notice($message, array $context = array()) { $this->entries[] = array('notice', $message, $context); }
        public function warning($message, array $context = array()) { $this->entries[] = array('warning', $message, $context); }
        public function error($message, array $context = array()) { $this->entries[] = array('error', $message, $context); }
    }

    class FakeMount {
        public function __construct(private $storage, private $path = '.recycle/123/Documents/example.jpg') {}
        public function getMountPoint() { return '/farid/files/Files'; }
        public $type = 'external';
        public function getMountType() { return $this->type; }
        public function getInternalPath($fullPath = null) {
            return $fullPath === null ? $this->path : ltrim(substr($fullPath, strlen($this->getMountPoint())), '/');
        }
        public function getStorage() { return $this->storage; }
    }

    class FakeNode implements Node {
        public function __construct(private $mount, private $storage) {}
        public function getMountPoint() { return $this->mount; }
        public function getStorage() { return $this->storage; }
        public function getInternalPath() { return $this->mount->getInternalPath(); }
    }

    class FakeUserFolder {
        public function getPath() { return '/farid/files'; }
    }

    class FakeRootFolder implements IRootFolder {
        public $requestedPath;
        public function __construct(public $mountManager) {}
        public function getUserFolder($uid) { return new FakeUserFolder(); }
        public function get($path) {
            $this->requestedPath = $path;
            return $this->mountManager->find($path);
        }
    }

    class FakeMountManager implements IMountManager {
        public $mount;
        public $node;
        public $findCalls = array();
        public function __construct($mount, $storage) {
            $this->mount = $mount;
            $this->node = new FakeNode($this->mount, $storage);
        }
        public function find($path) { $this->findCalls[] = $path; return $this->mount; }
        public function findIn($path) { return array(); }
    }

    class FakeLockingProvider implements ILockingProvider {
    }

    class FakeStorage implements ILockingStorage {
        public $files = array();
        public $directories = ['.recycle' => true, '.recycle/123' => true, '.recycle/123/Documents' => true];
        public $failDelete = false;
        public $refuse = false;
        public $noOp = false;
        public $blockExclusive = false;
        public $busyAttempts = 0;
        public $failCache = false;
        public $held = [];
        public $unavailable = false;
        public $deletable = true;
        public $cache;
        public $updater;
        public $removedCachePaths = array();
        public $removedUpdaterPaths = array();
        public $lockCalls = array();
        public $failOnLockCall = 0;
        public $localStorage = true;
        private $lockAttempts = 0;
        private $localRoot;
        public function __construct($paths = array('.recycle/123/Documents/example.jpg')) {
            $this->localRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ext-trash-test-' . uniqid('', true);
            mkdir($this->localRoot, 0777, true);
            foreach ($paths as $path) {
                $this->files[$path] = true;
                $parent = dirname($path);
                while ($parent !== '.' && $parent !== '') {
                    $this->directories[$parent] = true;
                    $parent = dirname($parent);
                }
            }
            foreach (array_keys($this->directories) as $directory) {
                $fullPath = $this->getSourcePath($directory);
                if (!is_dir($fullPath)) { mkdir($fullPath, 0777, true); }
            }
            foreach (array_keys($this->files) as $path) {
                $fullPath = $this->getSourcePath($path);
                if (!is_dir(dirname($fullPath))) { mkdir(dirname($fullPath), 0777, true); }
                file_put_contents($fullPath, 'test');
            }
            $this->cache = new FakeCache($this);
            $this->updater = new FakeUpdater($this);
        }
        public function __destruct() { $this->removeTree($this->localRoot); }
        private function removeTree($path) {
            if (is_link($path)) { unlink($path); return; }
            if (!is_dir($path)) { if (file_exists($path)) { unlink($path); } return; }
            foreach (array_diff(scandir($path), array('.', '..')) as $entry) { $this->removeTree($path . DIRECTORY_SEPARATOR . $entry); }
            rmdir($path);
        }
        public function getId() { return 'storage-1'; }
        public function instanceOfStorage($class) { return $this->localStorage && $class === \OC\Files\Storage\Local::class; }
        public function getSourcePath($path) { return $this->localRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$path); }
        public function test() { return !$this->unavailable; }
        public function file_exists($path) { return isset($this->files[$path]) || isset($this->directories[$path]); }
        public function isDeletable($path) { return $this->deletable; }
        public function filetype($path) { return isset($this->directories[$path]) ? 'dir' : (isset($this->files[$path]) ? 'file' : false); }
        public function isReadable($path) { return true; }
        public function is_dir($path) { return isset($this->directories[$path]); }
        public function opendir($path) { return isset($this->directories[$path]) ? opendir($this->getSourcePath($path)) : false; }
        public function unlink($path) {
            if ($this->failDelete) { throw new \RuntimeException('delete refused'); }
            if ($this->refuse) { return false; }
            if ($this->noOp) { return true; }
            unset($this->files[$path]);
            if (file_exists($this->getSourcePath($path))) { unlink($this->getSourcePath($path)); }
            return true;
        }
        public function rmdir($path) {
            if ($this->failDelete) { throw new \RuntimeException('delete refused'); }
            foreach (array_keys($this->files) as $file) {
                if (strpos($file, rtrim($path, '/') . '/') === 0) { unset($this->files[$file]); }
            }
            foreach (array_keys($this->directories) as $dir) {
                if ($dir === $path || strpos($dir, rtrim($path, '/') . '/') === 0) { unset($this->directories[$dir]); }
            }
            $this->removeTree($this->getSourcePath($path));
            return true;
        }
        public function acquireLock($path, $type, $provider) {
            $this->lockAttempts++;
            $this->lockCalls[] = array('lock', $path, $type);
            if ($type === ILockingProvider::LOCK_EXCLUSIVE && ($this->blockExclusive || $this->busyAttempts > 0)) {
                $this->busyAttempts--;
                throw new \OCP\Lock\LockedException('reader active');
            }
            if ($this->failOnLockCall === $this->lockAttempts) {
                throw new \OCP\Lock\LockedException('temporary contention');
            }
            $this->held[$path] = $type;
        }
        public function releaseLock($path, $type, $provider) {
            $this->lockCalls[] = ['unlock', $path, $type];
            if (($this->held[$path] ?? null) !== $type) { throw new \LogicException('Unowned unlock'); }
            unset($this->held[$path]);
        }
        public function getCache() { return $this->cache; }
        public function getUpdater() { return $this->updater; }
    }

    class FakeCache {
        private $storage;
        private $entries = array();
        public function __construct($storage) {
            $this->storage = $storage;
            foreach (array_keys($storage->files) as $path) { $this->entries[$path] = true; }
            foreach (array_keys($storage->directories) as $path) { $this->entries[$path] = true; }
        }
        public function inCache($path) { return isset($this->entries[$path]); }
        public function remove($path) {
            $this->storage->removedCachePaths[] = $path;
            foreach (array_keys($this->entries) as $entry) {
                if ($entry === $path || strpos($entry, rtrim($path, '/') . '/') === 0) { unset($this->entries[$entry]); }
            }
        }
    }

    class FakeUpdater {
        private $storage;
        public function __construct($storage) { $this->storage = $storage; }
        public function remove($path) {
            if ($this->storage->failCache) { throw new \RuntimeException('cache unavailable'); }
            $this->storage->removedUpdaterPaths[] = $path;
            $this->storage->cache->remove($path);
        }
        public function propagate($path) {}
    }

    class FakeUserSession implements \OCP\IUserSession {
        public $user = null;
        public function getUser() { return $this->user; }
    }
}
