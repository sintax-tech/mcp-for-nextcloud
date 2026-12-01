<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\{FilesScope, ProtectionScopeSnapshots};
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\FilesScopes;
use PHPUnit\Framework\TestCase;

/** A DAV listing reuses a complete scope only while its policy revision is unchanged. */
final class ProtectionScopeSnapshotsTest extends TestCase {
	private string $revision = '0';
	private int $reads = 0;
	private bool $stateFails = false;

	/**
	 * @param \Closure(string): mixed|null $onRead Optional snapshot interleaving.
	 * @return ProtectionScopeSnapshots Cache over a real immutable scope value.
	 */
	private function cache(?\Closure $onRead = null): ProtectionScopeSnapshots {
		$state = $this->createMock(PolicyStateMapper::class);
		$state->method('state')->willReturnCallback(function (): array {
			if ($this->stateFails) {
				throw new PolicyUnavailable('Cannot read policy revision');
			}
			return ['revision' => $this->revision, 'lock_seq' => '0', 'auth_epoch' => '0'];
		});
		$scope = $this->createMock(FilesScope::class);
		$scope->method('snapshot')->willReturnCallback(function (string $uid) use ($onRead) {
			$this->reads++;
			$items = $this->revision === '0' ? ['7'] : ['8'];
			if ($onRead !== null) { $onRead($uid); }
			return FilesScopes::snapshot($this, $items);
		});
		return new ProtectionScopeSnapshots($scope, $state);
	}

	/** @return void The per-node check does not rebuild policy for the same actor and revision. */
	public function testOneSnapshotPerActorAndRevision(): void {
		$cache = $this->cache();
		$first = $cache->forUser('alice');
		self::assertSame($first, $cache->forUser('alice'));
		self::assertSame(1, $this->reads);
		$cache->forUser('bob');
		self::assertSame(2, $this->reads);
		self::assertSame($first, $cache->forUser('alice'));
	}

	/** @return void A group revision without a UID list invalidates the cached predicate. */
	public function testNewRevisionRebuildsTheSnapshot(): void {
		$cache = $this->cache();
		self::assertTrue($cache->forUser('alice')->allows('files', ['7']));
		$this->revision = '1';
		self::assertFalse($cache->forUser('alice')->allows('files', ['7']));
		self::assertTrue($cache->forUser('alice')->allows('files', ['8']));
		self::assertSame(2, $this->reads);
	}

	/** @return void An unreadable policy is cached as unavailable for this revision, never as unrestricted. */
	public function testUnavailableSnapshotIsNotRebuiltForEveryNode(): void {
		$cache = $this->cache(static function (): void { throw new PolicyUnavailable('directory unavailable'); });
		self::assertNull($cache->forUser('alice'));
		self::assertNull($cache->forUser('alice'));
		self::assertSame(1, $this->reads);
		$this->revision = '1';
		self::assertNull($cache->forUser('alice'));
		self::assertSame(2, $this->reads);
	}

	/** @return void A changed revision fails closed after one assembly; no snapshot call or its effects repeat. */
	public function testRevisionChangeDuringAssemblyDoesNotRepeatTheRead(): void {
		$cache = $this->cache(function (): void { $this->revision = '1'; });
		try {
			$cache->forUser('alice');
			self::fail('Concurrent revision must not retry snapshot assembly');
		} catch (PolicyUnavailable) {
			self::assertSame(1, $this->reads);
		}
	}

	/** @return void Continuous concurrent writes never return a stale cached allow. */
	public function testUnstableRevisionFailsClosed(): void {
		$cache = $this->cache(function (): void { $this->revision = (string)((int)$this->revision + 1); });
		$this->expectException(PolicyUnavailable::class);
		$cache->forUser('alice');
	}
	/** @return void A failed revision read cannot return the prior revision's cached allow. */
	public function testStateReadFailureNeverReusesACachedAllow(): void {
		$cache = $this->cache();
		self::assertTrue($cache->forUser('alice')->allows('files', ['7']));
		$this->stateFails = true;
		$this->expectException(PolicyUnavailable::class);
		try { $cache->forUser('alice'); }
		finally { self::assertSame(1, $this->reads); }
	}

}
