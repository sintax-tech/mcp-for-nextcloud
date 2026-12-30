<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * In-memory Nextcloud ILockingProvider matching DBLockingProvider/MemcacheLockingProvider semantics:
 * multiple LOCK_SHARED holders coexist, LOCK_EXCLUSIVE requires zero other holders, changeLock upgrades/downgrades
 * an existing holder, and contention raises LockedException.
 */
final class InMemoryLockingProvider implements ILockingProvider {
	/** @var array<string, int> lock key => >0 shared count, -1 exclusive */
	public array $locks = [];
	/** @var list<string> trace of lock operations */
	public array $trace = [];
	/** @var list<string> trace entries that fail with a RuntimeException instead, without a change, as a lost database would */
	public array $failOn = [];

	public function isLocked($path, $type): bool {
		$current = $this->locks[$path] ?? 0;
		return $type === self::LOCK_EXCLUSIVE ? $current === -1 : $current > 0;
	}

	public function acquireLock($path, $type, ?string $readablePath = null): void {
		$this->trace[] = ($type === self::LOCK_EXCLUSIVE ? 'acquire-x ' : 'acquire-s ') . $path;
		$this->failIfAsked();
		$current = $this->locks[$path] ?? 0;
		if ($type === self::LOCK_EXCLUSIVE) {
			if ($current !== 0) {
				throw new LockedException($readablePath ?? $path);
			}
			$this->locks[$path] = -1;
			return;
		}
		if ($current < 0) {
			throw new LockedException($readablePath ?? $path);
		}
		$this->locks[$path] = $current + 1;
	}

	public function changeLock($path, $targetType): void {
		$this->trace[] = ($targetType === self::LOCK_EXCLUSIVE ? 'change-x ' : 'change-s ') . $path;
		$this->failIfAsked();
		$current = $this->locks[$path] ?? 0;
		if ($targetType === self::LOCK_EXCLUSIVE) {
			if ($current !== 1) {
				throw new LockedException($path);
			}
			$this->locks[$path] = -1;
			return;
		}
		if ($current !== -1) {
			throw new LockedException($path);
		}
		$this->locks[$path] = 1;
	}

	public function releaseLock($path, $type): void {
		$this->trace[] = ($type === self::LOCK_EXCLUSIVE ? 'release-x ' : 'release-s ') . $path;
		$this->failIfAsked();
		$current = $this->locks[$path] ?? 0;
		if ($type === self::LOCK_EXCLUSIVE) {
			if ($current === -1) {
				unset($this->locks[$path]);
			}
			return;
		}
		if ($current > 1) {
			$this->locks[$path] = $current - 1;
		} elseif ($current === 1) {
			unset($this->locks[$path]);
		}
	}

	public function releaseAll(): void {
		$this->locks = [];
	}

	private function failIfAsked(): void {
		if (in_array(end($this->trace), $this->failOn, true)) {
			throw new \RuntimeException('lock provider failed');
		}
	}
}
