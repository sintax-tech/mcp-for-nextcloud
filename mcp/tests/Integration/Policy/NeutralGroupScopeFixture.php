<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Policy;

use Closure;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeActivation;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Assert;
use Throwable;

/** GS-2's active families plus a neutral native group; this is policy setup, never a fabricated OAuth group-write tool. */
final class NeutralGroupScopeFixture {
	/** No instance or custom activation map. */
	private function __construct() {
	}

	/** @param string $uid Disposable OAuth actor, also used as a distinct group identity. @param Closure():void $action Real OAuth operations under the actor's personal scope. @return void Prove absent group restrictions before and after personal-scope calls, then remove only the fresh group. */
	public static function run(string $uid, Closure $action): void {
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
		$groups = Server::get(IGroupManager::class);
		Assert::assertNull($groups->get($uid), 'A fixture group must not already exist');
		$group = $groups->createGroup($uid);
		Assert::assertInstanceOf(\OCP\IGroup::class, $group);
		$failure = null;
		try {
			$user = Server::get(IUserManager::class)->get($uid);
			Assert::assertNotNull($user);
			$group->addUser($user);
			Assert::assertTrue($group->inGroup($user));
			self::assertNeutral($uid);
			$action();
			self::assertNeutral($uid);
		} catch (Throwable $error) { $failure = $error; throw $error; }
		finally {
			try { Assert::assertTrue($group->delete()); Assert::assertFalse($groups->groupExists($uid)); }
			catch (Throwable $cleanup) {
				if ($failure === null) { throw $cleanup; }
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 group cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
		}
	}
	/** @param string $uid Native group identity. @return void Activated policy with no persisted restriction cannot widen the personal scope. */
	private static function assertNeutral(string $uid): void {
		foreach (['files', 'calendar', 'tasks', 'deck'] as $module) {
			Assert::assertTrue(Server::get(GroupScopeActivation::class)->isActive($module));
			Assert::assertNull(Server::get(GroupResourceScopeMapper::class)->forModule($uid, $module));
		}
	}

}
