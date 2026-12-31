<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OC\Files\Storage\Wrapper;

use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;

/** The part of the native storage wrapper MCP overrides, with the bodies of Nextcloud 34.0.4 and 35.0.1. */
class Wrapper {
	/** @var IStorage|self|null wrapped storage; the native wrapper is an IStorage itself, which this part of it leaves out */
	protected IStorage|self|null $storage;

	/** @param array{storage: IStorage} $parameters wrapped storage */
	public function __construct(array $parameters) {
		$this->storage = $parameters['storage'];
	}

	/** @return IStorage|self wrapped storage */
	public function getWrapperStorage(): IStorage|self {
		return $this->storage;
	}

	/** @param class-string $class storage class @return bool whether this wrapper or the wrapped storage is one */
	public function instanceOfStorage(string $class): bool {
		return is_a($this, $class) || $this->getWrapperStorage()->instanceOfStorage($class);
	}

	/** @param string $source internal path @param string $target internal path @return bool native outcome */
	public function rename(string $source, string $target): bool {
		return $this->getWrapperStorage()->rename($source, $target);
	}

	/** @param IStorage $sourceStorage storage the item leaves @param string $sourceInternalPath internal path @param string $targetInternalPath internal path @return bool native outcome */
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		return $this->getWrapperStorage()->moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	/** @param string $path internal path @param int $type lock type @param ILockingProvider $provider native locks @return void */
	public function acquireLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->getWrapperStorage()->instanceOfStorage(ILockingStorage::class)) {
			$this->getWrapperStorage()->acquireLock($path, $type, $provider);
		}
	}

	/** @param string $path internal path @param int $type lock type @param ILockingProvider $provider native locks @return void */
	public function releaseLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->getWrapperStorage()->instanceOfStorage(ILockingStorage::class)) {
			$this->getWrapperStorage()->releaseLock($path, $type, $provider);
		}
	}

	/** @param string $path internal path @param int $type lock type @param ILockingProvider $provider native locks @return void */
	public function changeLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->getWrapperStorage()->instanceOfStorage(ILockingStorage::class)) {
			$this->getWrapperStorage()->changeLock($path, $type, $provider);
		}
	}
}
