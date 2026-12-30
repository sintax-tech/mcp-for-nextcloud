<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\ILockingStorage;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mounts of a {@see FakeTree}, one per storage id, each keeping the storage it was given or wrapped with, as
 * OC\Files\Mount\MountPoint does. View::rename asks them for both storages when it moves something.
 */
final class FakeMounts {
	/** @var array<string, object> storage each mount answers with now, wrapped or not, also of mounts replaced by {@see self::rebuild()} */
	public array $storages = [];
	/** @var array<string, object> storage each mount was created with */
	public array $originals = [];
	/** @var list<string> mount points found below any folder */
	public array $nested = [];
	/** @var list<string> absolute paths that are mount points themselves */
	public array $roots = [];
	/** @var bool whether both ends answer with one storage object although they are different mounts */
	public bool $sameObject = false;
	/** @var bool whether wrapping a mount is silently ignored */
	public bool $ignoreWrap = false;
	/** @var bool whether the storages filter their listing, as a Team folder with advanced permissions does */
	public bool $filtered = false;
	/** @var list<string> native storage calls: "rename from to" or "moveFromStorage from to" */
	public array $calls = [];
	/** @var array<string, string> storage id of both ends of a move while it runs: a moved node takes its own flags along, a path keeps its mount */
	public array $pinned = [];
	/** @var array<string, IMountPoint> */
	private array $mounts = [];
	/** @var string added to every storage id, so a mount built again can answer with another storage and other lock keys */
	public string $generation = '';
	/** Times the mounts were built, so an old mount keeps its own storage. */
	private int $builds = 0;
	/** @var (\Closure(): void)|null runs when a storage is asked to move something, before it does; throws for a storage that fails */
	public ?\Closure $onNative = null;
	/** @var array<string, list<callable>> listeners of the native events, in the order they run */
	private array $listeners = [];

	/**
	 * @param TestCase $test test that owns the doubles
	 * @param \Closure(string): string $storageId storage id of an absolute path, existing or not
	 * @param \Closure(string, string): bool $relocate effect of a native move, on absolute paths
	 * @param ILockingProvider $locking native locks of the tree
	 */
	public function __construct(private TestCase $test, private \Closure $storageId, private \Closure $relocate, private ILockingProvider $locking) {
	}

	/** @return IMountManager native manager answering from these mounts */
	public function manager(): IMountManager {
		$manager = $this->mock(IMountManager::class);
		$manager->method('find')->willReturnCallback(fn (string $path): IMountPoint => $this->at($path));
		$manager->method('findIn')->willReturnCallback(fn (string $path): array => array_map(
			fn (string $point): IMountPoint => $this->at($point),
			array_values(array_filter($this->nested, static fn (string $point): bool => str_starts_with($point, rtrim($path, '/') . '/'))),
		));
		return $manager;
	}

	/** Native tag assignments, empty unless a test gives its own. */
	public ?\OCP\SystemTag\ISystemTagObjectMapper $tagMapper = null;

	/** @return \OCP\SystemTag\ISystemTagObjectMapper native tag assignments of the request */
	public function tagAssignments(): \OCP\SystemTag\ISystemTagObjectMapper {
		return $this->tagMapper ??= $this->mock(\OCP\SystemTag\ISystemTagObjectMapper::class);
	}

	/** @return IEventDispatcher native dispatcher of the events of a move; a listener with the lowest priority runs last */
	public function events(): IEventDispatcher {
		$events = $this->mock(IEventDispatcher::class);
		$events->method('addListener')->willReturnCallback(function (string $name, callable $listener): void {
			$this->listeners[$name][] = $listener;
		});
		$events->method('removeListener')->willReturnCallback(function (string $name, callable $listener): void {
			$this->listeners[$name] = array_values(array_filter($this->listeners[$name] ?? [], static fn (callable $one): bool => $one !== $listener));
		});
		return $events;
	}

	/** @param string $name native event @param Event $event what its listeners receive, until one stops it @return void */
	public function dispatch(string $name, Event $event): void {
		foreach ($this->listeners[$name] ?? [] as $listener) {
			if ($event->isPropagationStopped()) {
				return;
			}
			$listener($event);
		}
	}

	/** @return int listeners still registered */
	public function listening(): int {
		return array_sum(array_map('count', $this->listeners));
	}

	/** @param string $path absolute path @return IMountPoint the mount that holds it */
	public function at(string $path): IMountPoint {
		$id = ($this->pinned[$path] ?? ($this->storageId)($path)) . $this->generation;
		if (isset($this->mounts[$id])) {
			return $this->mounts[$id];
		}
		$key = $id . '@' . $this->builds;
		$this->originals[$key] = $this->storages[$key] = $this->sameObject && $this->originals !== [] ? reset($this->originals) : $this->storage($id);
		$mount = $this->mock(IMountPoint::class);
		$mount->method('getStorage')->willReturnCallback(fn (): object => $this->storages[$key]);
		$mount->method('getInternalPath')->willReturnCallback(fn (string $absolute): string => in_array($absolute, $this->roots, true) ? '' : ltrim($absolute, '/'));
		$mount->method('getMountPoint')->willReturn('/' . $id . '/');
		$mount->method('wrapStorage')->willReturnCallback(function (callable $wrapper) use ($id, $key, $mount): void {
			if (!$this->ignoreWrap) {
				$this->storages[$key] = $wrapper('/' . $id . '/', $this->storages[$key], $mount);
			}
		});
		return $this->mounts[$id] = $mount;
	}

	/** Builds every mount again, as Nextcloud does when something resets the filesystem in the middle of a request. @param string $generation marks other storages behind the same paths */
	public function rebuild(string $generation = ''): void {
		$this->generation = $generation;
		$this->builds++;
		$this->mounts = [];
	}

	/**
	 * Another app of the server, told of the move by a hook: its listener ties with the last one of the gate and connects
	 * a slot that remaps the mounts after the last one of the gate. The new storage has other lock keys, held shared by
	 * someone else already; without that Nextcloud itself refuses to promote a lock it never took.
	 *
	 * @param FakeTree $tree tree whose moves are met @param list<string> $paths absolute paths of both ends @return void
	 */
	public function remapAfterTheGate(FakeTree $tree, array $paths): void {
		$other = new class($this, $paths) {
			/** @param FakeMounts $mounts mounts to replace @param list<string> $paths both ends */
			public function __construct(private FakeMounts $mounts, private array $paths) {
			}

			public function connect(): void {
				\OCP\Util::connectHook('OC_Filesystem', 'rename', $this, 'remap');
			}

			public function remap(): void {
				$this->mounts->rebuild('#2');
				foreach ($this->paths as $path) {
					$this->mounts->lock('acquireLock', $path, ILockingProvider::LOCK_SHARED);
				}
			}
		};
		$tree->beforeRename = fn (string $path) => in_array($path, $paths, true) ? $this->events()->addListener('\OCP\Files::preWrite', $other->connect(...), PHP_INT_MIN) : null;
	}

	/** @param string ...$paths both ends of a move that starts */
	public function pin(string ...$paths): void {
		$this->pinned = array_combine($paths, array_map($this->storageId, $paths));
	}

	/** A lock View takes through the storage of the mount that holds the path. @param 'acquireLock'|'changeLock'|'releaseLock' $call native call @param string $path absolute path @param int $type lock type */
	public function lock(string $call, string $path, int $type): void {
		$mount = $this->at($path);
		$mount->getStorage()->$call($mount->getInternalPath($path), $type, $this->locking);
	}

	/** The native call View::rename makes while it holds both paths exclusively. @param string $from absolute source @param string $to absolute target @return bool whether the storage moved it */
	public function rename(string $from, string $to): bool {
		$source = $this->at($from)->getStorage();
		$target = $this->at($to)->getStorage();
		return $source === $target
			? $source->rename(ltrim($from, '/'), ltrim($to, '/'))
			: $target->moveFromStorage($source, ltrim($from, '/'), ltrim($to, '/'));
	}

	/** @param string $id storage id, part of its lock keys @return object native storage that relocates nodes of the tree */
	private function storage(string $id): object {
		$storage = $this->mock(FakeLockingStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $class === ILockingStorage::class || ($this->filtered && $class === 'OCA\\GroupFolders\\ACL\\ACLStorageWrapper'));
		foreach (['acquireLock', 'changeLock', 'releaseLock'] as $call) {
			$storage->method($call)->willReturnCallback(static function (string $path, int $type, ILockingProvider $provider) use ($call, $id): void {
				$provider->$call($id . '::' . $path, $type);
			});
		}
		$storage->method('rename')->willReturnCallback(function (string $from, string $to): bool {
			$this->calls[] = "rename $from $to";
			($this->onNative)?->__invoke();
			return ($this->relocate)('/' . $from, '/' . $to);
		});
		$storage->method('moveFromStorage')->willReturnCallback(function (object $source, string $from, string $to): bool {
			$this->calls[] = "moveFromStorage $from $to";
			return ($this->relocate)('/' . $from, '/' . $to);
		});
		return $storage;
	}

	/** @template T @param class-string<T> $type interface @return T mock */
	private function mock(string $type): object {
		return (new \ReflectionMethod($this->test, 'createMock'))->invoke($this->test, $type);
	}
}
