<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\MembershipReader;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeMember, GroupScopeNavigation, GroupScopeSource};
use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\{IGroupManager, IUser, IUserManager};
use PHPUnit\Framework\TestCase;

/** The group picker delegates to existing member collection sources only after fresh admission. */
final class GroupScopeNavigationTest extends TestCase {
	/** @var list<string> Mutable native membership to exercise reuse of an open picker. */
	private array $members = ['alice'];
	/** @var NativeResourceEnumerator Existing metadata source, observed at its public boundary. */
	private NativeResourceEnumerator $resources;

	/** @return GroupScopeNavigation Real membership admission with a mock of the existing enumeration port. */
	private function navigation(): GroupScopeNavigation {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn (): array => ['team' => $this->members], 'LDAP')]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($user);
		$this->resources = $this->createMock(NativeResourceEnumerator::class);
		return new GroupScopeNavigation(new GroupScopeMember($users, new MembershipReader($groups), new GroupScopeSource($groups)), $this->resources);
	}

	/** @return void Search and pagination retain the existing source contract with the chosen member UID. */
	public function testCandidatesUseTheMemberNotTheGroupAsResourceOwner(): void {
		$navigation = $this->navigation();
		$page = ['items' => [['id' => '42', 'name' => 'Shared collection']], 'page' => 2, 'hasMore' => false];
		$this->resources->expects(self::once())->method('candidates')->with('alice', 'files', 'Shared', 2, '10')->willReturn($page);
		self::assertSame($page, $navigation->candidates('team', 'alice', 'files', 'Shared', 2, '10'));
	}

	/** @return void A member removed after the picker opened cannot make the next native read. */
	public function testMembershipIsCheckedBeforeEveryNativeRead(): void {
		$navigation = $this->navigation();
		$this->resources->expects(self::once())->method('candidates')->willReturn(['items' => []]);
		$navigation->candidates('team', 'alice', 'files', '', 1, null);
		$this->members = [];
		$this->expectException(InvalidArgumentException::class);
		$navigation->candidates('team', 'alice', 'files', '', 1, null);
	}

	/** @return void Invisible items keep only their opaque identity, without names supplied by any other context. */
	public function testInvisibleReadbackCannotLeakMetadataOrClaimTheResourceWasDeleted(): void {
		$navigation = $this->navigation();
		$this->resources->expects(self::once())->method('describe')->with('alice', 'deck', ['42', '43'])->willReturn([
			['id' => '42', 'found' => true, 'name' => 'Visible board', 'path' => null, 'excluded' => false],
			['id' => '43', 'found' => false, 'name' => 'Secret title', 'path' => '/secret', 'excluded' => true],
		]);
		self::assertSame([
			['id' => '42', 'found' => true, 'name' => 'Visible board', 'path' => null, 'excluded' => false],
			['id' => '43', 'memberVisible' => false],
		], $navigation->describe('team', 'alice', 'deck', ['42', '43']));
	}

	/** @return void Confirmation rechecks membership before asking the same source to validate the IDs. */
	public function testValidationUsesTheSameMemberAndRefusesAStaleContext(): void {
		$navigation = $this->navigation();
		$this->resources->expects(self::once())->method('inaccessible')->with('alice', 'calendar', ['42'])->willReturn(['42']);
		self::assertSame(['42'], $navigation->inaccessible('team', 'alice', 'calendar', ['42']));
		$this->members = [];
		$this->expectException(InvalidArgumentException::class);
		$navigation->inaccessible('team', 'alice', 'calendar', []);
	}
}
