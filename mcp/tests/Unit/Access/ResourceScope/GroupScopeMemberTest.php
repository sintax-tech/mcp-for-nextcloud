<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{MembershipReader, PolicyUnavailable};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeMember, GroupScopeSource};
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\{IGroupManager, IUser, IUserManager};
use PHPUnit\Framework\TestCase;

/** A GID has no native resource owner: a separately chosen member is validated before existing picker sources run. */
final class GroupScopeMemberTest extends TestCase {
	/** @var array<string,list<string>> Live membership, not user scopes or persisted member copies. */
	private array $members = ['team' => ['alice']];
	/** @var list<\OCP\GroupInterface> Registered native directory sources. */
	private array $backends = [];
	/** @var list<string> Existing users, including a user whose UID happens to equal the GID. */
	private array $users = ['alice', 'bob', 'team'];

	/** @return GroupScopeMember Admission over the actual fresh MembershipReader and source predicate. */
	private function admission(): GroupScopeMember {
		if ($this->backends === []) {
			$this->backends = [new ArrayGroupBackend(fn (): array => $this->members, 'LDAP')];
		}
		$manager = $this->createMock(IGroupManager::class);
		$manager->method('getBackends')->willReturnCallback(fn (): array => $this->backends);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!in_array($uid, $this->users, true)) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		return new GroupScopeMember($users, new MembershipReader($manager), new GroupScopeSource($manager));
	}

	/** @return void A uniquely identified LDAP group may restrict using an actual member's navigation context. */
	public function testAValidLdapMemberIsAcceptedWithoutGrantingAnything(): void {
		$this->admission()->require('team', 'alice');
		self::assertSame(['team' => ['alice']], $this->members);
	}

	/** @return void Membership is read again when the same picker context is reused. */
	public function testRemovingTheMemberInvalidatesTheNextRead(): void {
		$admission = $this->admission();
		$admission->require('team', 'alice');
		$this->members['team'] = [];
		$this->expectException(InvalidArgumentException::class);
		$admission->require('team', 'alice');
	}

	/** @return void A UID equal to a GID is not implicitly a member or a resource owner. */
	public function testTheSameNamedUserDoesNotBecomeTheGroupContext(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->admission()->require('team', 'team');
	}

	/** @return void An existing user outside the selected group is refused. */
	public function testANonMemberIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->admission()->require('team', 'bob');
	}

	/** @return void A missing user is not usable as a native navigation context. */
	public function testAnUnknownUserIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->admission()->require('team', 'missing');
	}

	/** @return void The picker cannot use an ambiguous GID even if membership is returned by both sources. */
	public function testAnAmbiguousGroupSourceIsUnavailable(): void {
		$members = fn (): array => $this->members;
		$this->backends = [new ArrayGroupBackend($members, 'Database'), new ArrayGroupBackend($members, 'LDAP')];
		$this->expectException(PolicyUnavailable::class);
		$this->admission()->require('team', 'alice');
	}
}
