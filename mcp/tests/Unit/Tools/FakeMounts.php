<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use PHPUnit\Framework\TestCase;

/**
 * The mounts of a {@see FakeTree}, one per storage id, each keeping the storage it was given or wrapped with, as
 * OC\Files\Mount\MountPoint does. View::rename asks them for both storages when it moves something.
 */
final class FakeMounts {
	/** @var array<string, object> storage each mount answers with now, wrapped or not */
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
	/** @var bool whether a move goes to the original storage, as if the native code kept a reference to it */
	public bool $bypass = false;
	/** @var list<string> native storage calls: "rename from to" or "moveFromStorage from to" */
	public array $calls = [];
	/** @var array<string, IMountPoint> */
	private array $mounts = [];

	/**
	 * @param TestCase $test test that owns the doubles
	 * @param \Closure(string): string $storageId storage id of an absolute path, existing or not
	 * @param \Closure(string, string): bool $relocate effect of a native move, on absolute paths
	 */
	public function __construct(private TestCase $test, private \Closure $storageId, private \Closure $relocate) {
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

	/** @param string $path absolute path @return IMountPoint the mount that holds it */
	public function at(string $path): IMountPoint {
		$id = ($this->storageId)($path);
		if (isset($this->mounts[$id])) {
			return $this->mounts[$id];
		}
		$this->originals[$id] = $this->storages[$id] = $this->sameObject && $this->originals !== [] ? reset($this->originals) : $this->storage();
		$mount = $this->mock(IMountPoint::class);
		$mount->method('getStorage')->willReturnCallback(fn (): object => $this->storages[$id]);
		$mount->method('getInternalPath')->willReturnCallback(fn (string $absolute): string => in_array($absolute, $this->roots, true) ? '' : ltrim($absolute, '/'));
		$mount->method('getMountPoint')->willReturn('/' . $id . '/');
		$mount->method('wrapStorage')->willReturnCallback(function (callable $wrapper) use ($id, $mount): void {
			if (!$this->ignoreWrap) {
				$this->storages[$id] = $wrapper('/' . $id . '/', $this->storages[$id], $mount);
			}
		});
		return $this->mounts[$id] = $mount;
	}

	/** The native call View::rename makes while it holds both paths exclusively. @param string $from absolute source @param string $to absolute target @return bool whether the storage moved it */
	public function rename(string $from, string $to): bool {
		if ($this->bypass) {
			return ($this->relocate)($from, $to);
		}
		$source = $this->at($from)->getStorage();
		$target = $this->at($to)->getStorage();
		return $source === $target
			? $source->rename(ltrim($from, '/'), ltrim($to, '/'))
			: $target->moveFromStorage($source, ltrim($from, '/'), ltrim($to, '/'));
	}

	/** @return object native storage that relocates nodes of the tree */
	private function storage(): object {
		$storage = $this->mock(FakeLockingStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $this->filtered && $class === 'OCA\\GroupFolders\\ACL\\ACLStorageWrapper');
		$storage->method('rename')->willReturnCallback(function (string $from, string $to): bool {
			$this->calls[] = "rename $from $to";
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
