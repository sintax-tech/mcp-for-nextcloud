<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Integration\ShareAudience;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCP\{IGroup, IGroupManager, IUser, IUserManager};
use OCP\Share\IManager;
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
}
