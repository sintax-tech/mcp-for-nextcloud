<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\Storage\IStorage;

/**
 * Runs a check inside one native folder move, at the only point where Nextcloud holds the source exclusively.
 *
 * View::rename, read in Nextcloud 34.0.4 and 35.0.1, takes shared locks on both paths, emits the `rename` signal,
 * promotes both locks to exclusive and only then calls the storage: `rename` on one storage, `moveFromStorage` on the
 * target storage between two. It downgrades the locks right after that call. No event, hook or public method runs in
 * between, and an exclusive lock taken from outside makes View::rename refuse its own promotion, because native locks
 * are not reentrant. The storage call is therefore the only point where nothing can be created below the source.
 *
 * It acts once, on the exact pair of paths it was armed for. Any other call, and every call after
 * {@see self::disarm()}, goes to the wrapped storage unchanged.
 */
final class ExclusiveMoveWrapper extends Wrapper {
	/** Check still to run, null once it ran or the operation ended. */
	private ?\Closure $check;
	/** Whether the check ran and allowed the move. */
	private bool $passed = false;

	/**
	 * @param IStorage $storage storage the mount had
	 * @param string $source internal path the folder leaves
	 * @param string $target internal path the folder takes
	 * @param callable(): void $check throws to stop the move before the storage changes anything
	 */
	public function __construct(IStorage $storage, private string $source, private string $target, callable $check) {
		parent::__construct(['storage' => $storage]);
		$this->check = $check(...);
	}

	/** @param string $source internal path @param string $target internal path @return bool native outcome */
	#[\Override]
	public function rename(string $source, string $target): bool {
		$this->verify($source, $target);
		return parent::rename($source, $target);
	}

	/** @param IStorage $sourceStorage storage the folder leaves @param string $sourceInternalPath internal path there @param string $targetInternalPath internal path here @return bool native outcome */
	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		$this->verify($sourceInternalPath, $targetInternalPath);
		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	/** @return bool whether the check ran and allowed the move */
	public function passed(): bool {
		return $this->passed;
	}

	/** Ends the operation: from here on this is a plain delegate, even where another wrapper still holds it. */
	public function disarm(): void {
		$this->check = null;
	}

	/** @param string $source internal path @param string $target internal path @return void @throws \Throwable what the check refuses with */
	private function verify(string $source, string $target): void {
		if ($this->check === null || $source !== $this->source || $target !== $this->target) {
			return;
		}
		$check = $this->check;
		$this->check = null;
		$check();
		$this->passed = true;
	}
}
