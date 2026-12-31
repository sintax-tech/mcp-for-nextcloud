<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Forms\Service\CirclesService;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Integration\ShareAudience;
use OCA\Mcp\Modules\Forms\Presentation\LinkMessages;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCP\{IGroup, IGroupManager, IUser, IUserManager};
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Tests Forms' connection to the real shared administrator audience rules. */
final class ShareAudienceTest extends TestCase {
	/** @return void Local accounts and groups require exact IDs and common membership under the admin rule. */
	public function testDirectAndInstanceAudienceFollowTheAdministrator(): void {
		$users = $this->createStub(IUserManager::class);
		$list = [];
		foreach (['alice', 'bob', 'carol'] as $uid) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('getDisplayName')->willReturn(ucfirst($uid));
			$user->method('isEnabled')->willReturn(true);
			$list[$uid] = $user;
		}
		$users->method('get')->willReturnCallback(static fn (string $id): ?IUser => $list[strtolower($id)] ?? null);
		$group = $this->createStub(IGroup::class);
		$group->method('getGID')->willReturn('staff');
		$group->method('getDisplayName')->willReturn('Staff');
		$group->method('inGroup')->willReturn(true);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('get')->willReturnCallback(static fn (string $id): ?IGroup => strtolower($id) === 'staff' ? $group : null);
		$groups->method('getUserGroupIds')->willReturnCallback(static fn (IUser $user): array => $user->getUID() === 'carol' ? ['other'] : ['staff']);
		$manager = $this->createStub(IManager::class);
		$manager->method('shareApiEnabled')->willReturn(true);
		$manager->method('allowGroupSharing')->willReturn(true);
		$manager->method('shareWithGroupMembersOnly')->willReturn(true);
		$audience = new ShareAudience(new ShareAudienceRules($manager, $users, $groups), $manager, $users, $groups);
		$get = static fn () => throw new \LogicException();
		self::assertSame('Bob', $audience->direct('alice', 'user', 'bob', $get)['label']);
		self::assertSame('Staff', $audience->direct('alice', 'group', 'staff', $get)['label']);
		foreach ([['user', 'Bob'], ['group', 'STAFF'], ['user', 'carol']] as [$type, $id]) {
			try {
				$audience->direct('alice', $type, $id, $get);
				self::fail('A forbidden recipient was admitted');
			} catch (ToolFailure $error) {
				self::assertSame($id === 'carol' ? ShareMessages::policy('group_members') : ShareMessages::recipient(), $error->getMessage());
			}
		}
		$this->expectExceptionMessage(ShareMessages::instanceDenied());
		$audience->instance('alice', new \stdClass(), ['permitAllUsers' => true, 'showToAllUsers' => false]);
	}
	/** @return iterable<string,array{bool,bool,bool,bool,?string}> Core and Forms public-link policy cases. */
	public static function linkPolicies(): iterable {
		yield 'core sharing off' => [false, false, true, true, 'disabled'];
		yield 'owner cannot share' => [true, true, true, true, 'account'];
		yield 'core links off' => [true, false, false, true, 'links'];
		yield 'Forms links off' => [true, false, true, false, 'links'];
		yield 'both allow the link' => [true, false, true, true, null];
	}

	/** @return void Core and Forms must both allow publication and a direct share grant does not decide link policy. */
	#[DataProvider('linkPolicies')]
	public function testPublicLinkUsesCoreAndFormsAdministratorSettings(bool $coreShares, bool $actorDisabled,
		bool $coreLinks, bool $formsLinks, ?string $reason): void {
		$manager = $this->createStub(IManager::class);
		$manager->method('shareApiEnabled')->willReturn($coreShares);
		$manager->method('sharingDisabledForUser')->willReturn($actorDisabled);
		$manager->method('shareApiAllowLinks')->willReturn($coreLinks);
		$manager->method('allowGroupSharing')->willReturn(false);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		$groups = $this->createStub(IGroupManager::class);
		$audience = new ShareAudience(new ShareAudienceRules($manager, $users, $groups), $manager, $users, $groups);
		$config = new class($formsLinks) {
			public function __construct(private bool $allow) {}
			public function getAllowPublicLink(): bool { return $this->allow; }
		};
		if ($reason !== null) {
			$this->expectExceptionMessage($reason === 'links' ? LinkMessages::disabled() : ShareMessages::policy($reason));
		} else {
			$this->expectNotToPerformAssertions();
		}
		$audience->publicLink('alice', $config);
	}

	/** @return iterable<string,array{bool,string,int,bool,bool}> Team resolution and membership outcomes. */
	public static function teamCases(): iterable {
		yield 'exact local Team at the limit' => [true, 'exact-team', 1000, false, true];
		yield 'different native ID' => [true, 'other-team', 1, false, false];
		yield 'remote Team' => [false, 'exact-team', 1, false, false];
		yield 'external member' => [true, 'exact-team', 1, true, false];
		yield 'too many members' => [true, 'exact-team', 1001, false, false];
	}

	/** @return void Team grants verify the visible local ID and bound complete local membership. */
	#[DataProvider('teamCases')]
	public function testRestrictedTeamUsesExactIdentityAndBoundedLocalMembership(bool $local, string $nativeId,
		int $size, bool $external, bool $allowed): void {
		require_once __DIR__ . '/../Collectives/NativeTeams.php';
		require_once __DIR__ . '/../../Tools/Deck/Stubs/recipient_circle.php';
		if (!class_exists(CirclesService::class)) {
			class_alias(ShareNativeCirclesStub::class, CirclesService::class);
		}
		$member = new class($external) {
			public function __construct(private bool $external) {}
			public function getLevel(): int { return Member::LEVEL_MEMBER; }
			public function getUserType(): int { return Member::TYPE_USER; }
			public function getUserId(): string { return 'bob'; }
			public function isLocal(): bool { return !$this->external; }
		};
		$team = new class($nativeId, $local, $size, $member) extends Circle {
			public function __construct(string $id, private bool $local, private int $size, private object $member) {
				parent::__construct($id, ['name' => 'Local Team', 'owner' => 'alice', 'members' => ['bob']]);
			}
			public function isLocal(): bool { return $this->local; }
			public function getInheritedMembers(bool $detailed = false): array { return array_fill(0, $this->size, $this->member); }
		};
		$circles = $this->createStub(CirclesService::class);
		$circles->method('getVisibleCircle')->with('exact-team')->willReturn($team);
		$teams = $this->createMock(CirclesManager::class);
		$teams->expects($local && $nativeId === 'exact-team' ? self::once() : self::never())->method('startSuperSession');
		$teams->expects($local && $nativeId === 'exact-team' ? self::once() : self::never())->method('stopSession');
		$teams->method('getCircle')->with('exact-team')->willReturn($team);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $id): IUser {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($id);
			$user->method('getDisplayName')->willReturn($id);
			$user->method('isEnabled')->willReturn(true);
			return $user;
		});
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturn(['staff']);
		$manager = $this->createStub(IManager::class);
		$manager->method('shareApiEnabled')->willReturn(true);
		$manager->method('allowGroupSharing')->willReturn(true);
		$manager->method('shareWithGroupMembersOnly')->willReturn(true);
		$audience = new ShareAudience(new ShareAudienceRules($manager, $users, $groups), $manager, $users, $groups);
		if (!$allowed) {
			$this->expectExceptionMessage(ShareMessages::recipient());
		}
		$result = $audience->direct('alice', 'team', 'exact-team', static fn (string $type) => match ($type) {
			CirclesService::class => $circles,
			CirclesManager::class => $teams,
		});
		self::assertSame(['label' => 'Local Team', 'members' => ['bob']], $result);
	}

}


/** The Forms-specific visibility adapter's single method, supplied lazily for these isolated unit cases. */
class ShareNativeCirclesStub {
	public function getVisibleCircle(string $id): ?Circle { return null; }
}
