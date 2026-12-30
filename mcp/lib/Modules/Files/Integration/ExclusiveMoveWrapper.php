<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Runs a check inside one native folder move, at the only point where Nextcloud holds the source exclusively.
 *
 * View::rename, read in Nextcloud 34.0.4 and 35.0.1, takes shared locks on both paths, emits the `rename` signal,
 * promotes the lock of the source and then the one of the target to exclusive, and only then calls the storage:
 * `rename` on one storage, `moveFromStorage` on the target storage between two. It downgrades both right after that
 * call. No event, hook or public method runs between the promotion and the storage call, so nothing can be created
 * below the source there.
 *
 * The operation already holds the target exclusively when the native move starts, and only this wrapper answers for
 * that lock. A native move that does not come through it, because a listener rebuilt or replaced the mount, therefore
 * fails to lock the target and changes nothing. After the storage call the lock is the native one, downgraded and
 * released by View::rename as usual.
 *
 * It acts once, for one source storage and one pair of paths. Any other move onto the target is refused while the
 * operation runs. Everything else, and every call after {@see self::disarm()}, goes to the wrapped storage unchanged.
 */
final class ExclusiveMoveWrapper extends Wrapper {
	/** Whether the check is still to run. */
	private bool $armed = true;
	/** Whether the exclusive lock of the target is still the one the operation took. */
	private bool $held = true;
	/** Shared locks asked for on the target meanwhile, covered by the exclusive one. */
	private int $shared = 0;
	/** Whether the native move promoted both locks through this wrapper. */
	private bool $promoted = false;
	/** Whether the check ran and allowed the move. */
	private bool $passed = false;

	/**
	 * @param IStorage $storage storage the target mount had, with the target path locked exclusively
	 * @param IStorage|null $sourceStorage storage the folder leaves, null when it is the mount of this wrapper
	 * @param string $source internal path the folder leaves
	 * @param string $target internal path the folder takes
	 * @param \Closure(): void $placed throws when the mounts are no longer the ones of the operation
	 * @param \Closure(): void $check throws to stop the move before the storage changes anything
	 */
	public function __construct(IStorage $storage, private ?IStorage $sourceStorage, private string $source,
		private string $target, private \Closure $placed, private \Closure $check) {
		parent::__construct(['storage' => $storage]);
	}

	/** @param string $source internal path @param string $target internal path @return bool native outcome */
	#[\Override]
	public function rename(string $source, string $target): bool {
		$this->verify(null, $source, $target);
		return parent::rename($source, $target);
	}

	/** @param IStorage $sourceStorage storage the folder leaves @param string $sourceInternalPath internal path there @param string $targetInternalPath internal path here @return bool native outcome */
	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		$this->verify($sourceStorage, $sourceInternalPath, $targetInternalPath);
		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	/** @param string $path internal path @param int $type native lock type @param ILockingProvider $provider native locks @return void */
	#[\Override]
	public function acquireLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->answersFor($path) && $type === ILockingProvider::LOCK_SHARED) {
			$this->shared++;
			return;
		}
		parent::acquireLock($path, $type, $provider);
	}

	/** @param string $path internal path @param int $type native lock type @param ILockingProvider $provider native locks @return void */
	#[\Override]
	public function releaseLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->answersFor($path) && $type === ILockingProvider::LOCK_SHARED) {
			$this->shared = max(0, $this->shared - 1);
			return;
		}
		parent::releaseLock($path, $type, $provider);
	}

	/**
	 * @param string $path internal path
	 * @param int $type native lock type
	 * @param ILockingProvider $provider native locks
	 * @return void
	 * @throws LockedException when something else in this request uses the target
	 * @throws FolderMoveRefused when the mounts changed since the operation started
	 */
	#[\Override]
	public function changeLock(string $path, int $type, ILockingProvider $provider): void {
		if ($this->answersFor($path)) {
			if ($type === ILockingProvider::LOCK_EXCLUSIVE) {
				if ($this->shared !== 1) {
					throw new LockedException($path);
				}
				($this->placed)();
				$this->promoted = true;
				return;
			}
			$this->held = false;
		}
		parent::changeLock($path, $type, $provider);
	}

	/** @return bool whether the check ran and allowed the move */
	public function passed(): bool {
		return $this->passed;
	}

	/** @return bool whether the native move started here and went on around this wrapper, where the lock of the target stopped it */
	public function bypassed(): bool {
		return $this->held && $this->shared > 0;
	}

	/**
	 * Ends the operation: from here on this is a plain delegate, even where another wrapper still holds it.
	 *
	 * A bypassed native move may already have released the lock of the target, and another request may hold it by now.
	 * Nextcloud releases what is really left of it at the end of the request.
	 *
	 * @param ILockingProvider $provider native locks
	 * @return void
	 */
	public function disarm(ILockingProvider $provider): void {
		$release = $this->held && $this->shared === 0;
		$this->armed = $this->held = false;
		if ($release) {
			parent::releaseLock($this->target, ILockingProvider::LOCK_EXCLUSIVE, $provider);
		}
	}

	/** @param string $path internal path @return bool whether the operation still holds the lock of that path */
	private function answersFor(string $path): bool {
		return $this->held && $path === $this->target;
	}

	/** @param IStorage|null $sourceStorage storage the item leaves, null for this one @param string $source internal path @param string $target internal path @return void @throws \Throwable what the check refuses with */
	private function verify(?IStorage $sourceStorage, string $source, string $target): void {
		if (!$this->armed || $target !== $this->target) {
			return;
		}
		if (!$this->promoted || $source !== $this->source || $sourceStorage !== $this->sourceStorage) {
			throw FolderMoveRefused::unproved();
		}
		$this->armed = false;
		($this->check)();
		$this->passed = true;
	}
}
