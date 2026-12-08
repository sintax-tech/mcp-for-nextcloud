<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Resolution\ScopeResolution;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeReader, GroupScopeSource};
use OCA\Mcp\Access\ResourceScope\ScopeGuard;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/** Groups without stored restrictions remain neutral, independently of their directory sources. */
final class GroupScopeReaderTest extends TestCase {
	private ScopeFixture $fx;
	private GroupResourceScopeMapper $mapper;

	/** @return void Use the packaged group schema, not a permissive mapper double. */
	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		GroupScopeTestSchema::install($this, $this->fx->database);
		$this->mapper = new GroupResourceScopeMapper($this->fx->db);
	}

	/**
	 * @param list<string> $gids Fresh membership.
	 * @param list<\OCP\GroupInterface> $backends Sources returned by the native manager.
	 * @return ScopeGuard Complete scope snapshot.
	 */
	private function guard(array $gids, array $backends): ScopeGuard {
		$manager = $this->createMock(IGroupManager::class);
		$manager->method('getBackends')->willReturn($backends);
		return ScopeGuard::read($this->fx->scopes, 'alice', new GroupScopeReader($this->mapper, new GroupScopeSource($manager)), $gids);
	}

	/** @return void Guests/user_saml groups without a mode cannot make the published families unavailable. */
	public function testGuestsGroupWithoutRestrictionRemainsUnrestricted(): void {
		$guard = $this->guard(['guest_app'], [new ArrayGroupBackend(static fn (): array => ['guest_app' => ['alice']], 'Guests')]);
		foreach (['files', 'calendar', 'tasks', 'deck'] as $module) {
			self::assertSame(ScopeResolution::UNRESTRICTED, $guard->resolution($module)->mode);
			self::assertTrue($guard->allows($module, ['12']));
		}
	}

	/** @return void A duplicate GID without a stored mode is neutral too. */
	public function testAmbiguousGroupWithoutRestrictionRemainsUnrestricted(): void {
		$members = static fn (): array => ['admin' => ['alice']];
		$guard = $this->guard(['admin'], [new ArrayGroupBackend($members, 'Database'), new ArrayGroupBackend($members, 'LDAP')]);
		foreach (['files', 'calendar', 'tasks', 'deck'] as $module) {
			self::assertSame(ScopeResolution::UNRESTRICTED, $guard->resolution($module)->mode);
			self::assertTrue($guard->allows($module, ['12']));
		}
	}

	/** @return void The restriction source is never consulted when storage proves there is no mode. */
	public function testAbsentGroupsNeverConsultTheirSource(): void {
		$manager = $this->createMock(IGroupManager::class);
		$manager->expects($this->never())->method('getBackends');
		$guard = ScopeGuard::read($this->fx->scopes, 'alice', new GroupScopeReader($this->mapper, new GroupScopeSource($manager)), ['team']);
		self::assertTrue($guard->allows('files', ['12']));
	}

	/** @return void A stored restriction still requires a reliable source. */
	public function testStoredRestrictionFromAnUntrustedSourceFailsClosed(): void {
		$this->store(['12']);
		$guard = $this->guard(['team'], [new ArrayGroupBackend(static fn (): array => ['team' => ['alice']], 'user_saml')]);
		$this->expectException(PolicyUnavailable::class);
		$guard->allows('files', ['12']);
	}

	/** @return void Read errors never become a neutral absence of policy. */
	public function testStorageReadFailureRemainsUnavailable(): void {
		$this->fx->database->dbal->executeStatement('DROP TABLE mcp_group_scope_modes');
		$guard = $this->guard(['team'], []);
		$this->expectException(PolicyUnavailable::class);
		$guard->allows('files', ['12']);
	}

	/** @return void A narrowing with the same candidate union changes the canonical plan predicates. */
	public function testPredicatesRecordANarrowingHiddenByTheCandidateUnion(): void {
		$this->fx->writer()->setResourceScope($this->fx->revision(), 'root', 'alice', 'files', [$this->fx->projects, $this->fx->archive]);
		$members = [new ArrayGroupBackend(static fn (): array => ['team' => ['alice']])];
		$this->store([$this->fx->projects, $this->fx->archive]);
		$before = $this->guard(['team'], $members);
		$this->store([$this->fx->projects]);
		$after = $this->guard(['team'], $members);
		self::assertSame($before->items('files'), $after->items('files'));
		self::assertNotSame($before->predicates('files'), $after->predicates('files'));
		self::assertNull($after->predicates('calendar'));
	}

	/**
	 * @param list<string> $items Canonical selection to persist in the real fixture transaction.
	 * @return void
	 */
	private function store(array $items): void {
		$this->fx->db->beginTransaction();
		try {
			$this->mapper->replace('team', 'files', \OCA\Mcp\Access\ResourceScope\Groups\GroupScope::normalize('files', $items), '0');
			$this->fx->db->commit();
		} catch (\Throwable $e) {
			$this->fx->db->rollBack();
			throw $e;
		}
	}
}
