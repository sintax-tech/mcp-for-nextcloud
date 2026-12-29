<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** A locking provider whose storage fails at one step. As the server's, it releases a key whoever holds it. */
final class FailingLocks implements ILockingProvider {
	/** Whether the key is held, by anybody. */
	public bool $held = false;
	/** @var list<string> "acquire" and "release", in order */
	public array $calls = [];

	/** @param string $step "check" (every look at the key), "before" or "after" the key is taken, or "release" */
	public function __construct(private string $step) {
	}

	/** {@inheritDoc} */
	public function isLocked(string $path, int $type): bool {
		$this->fail('check');
		return $this->held;
	}

	/** {@inheritDoc} */
	public function acquireLock(string $path, int $type, ?string $readablePath = null): void {
		$this->calls[] = 'acquire';
		$this->fail('before');
		if ($this->held) {
			throw new LockedException($path);
		}
		$this->held = true;
		$this->fail('after');
	}

	/** {@inheritDoc} */
	public function releaseLock(string $path, int $type): void {
		$this->calls[] = 'release';
		$this->fail('release');
		$this->held = false;
	}

	/** {@inheritDoc} */
	public function changeLock(string $path, int $targetType): void {
	}

	/** {@inheritDoc} */
	public function releaseAll(): void {
	}

	/**
	 * @param string $step step being carried out
	 * @return void
	 */
	private function fail(string $step): void {
		if ($step === $this->step) {
			throw new \RuntimeException('lock storage gone');
		}
	}
}
