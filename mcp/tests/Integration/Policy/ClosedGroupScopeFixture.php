<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Policy;

use Closure;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeActivation;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Assert;
use Throwable;

/** GS-0's shipped barrier plus a neutral native group; this is policy setup, never a fabricated OAuth group-write tool. */
final class ClosedGroupScopeFixture {
	/** No instance or custom activation map. */
	private function __construct() {
	}

	/** @param string $uid Disposable OAuth actor, also used as a distinct group identity. @param Closure():void $action Real OAuth operations under the actor's personal scope. @return void Assert every group command is refused without persistence, then remove only the fresh group. */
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
			foreach (['files', 'calendar', 'tasks', 'deck'] as $module) {
				Assert::assertFalse(Server::get(GroupScopeActivation::class)->isActive($module), 'Replace this barrier scene when GS-2 opens the family');
				$before = Server::get(PolicyStateMapper::class)->state();
				Assert::assertNull(Server::get(GroupResourceScopeMapper::class)->forModule($uid, $module));
				try {
					Server::get(PolicyWriter::class)->setGroupResourceScope($before['revision'], 'admin', $uid, $module, []);
					Assert::fail('A closed group scope was persisted');
				} catch (ScopeInactive) {
				}
				Assert::assertSame($before, Server::get(PolicyStateMapper::class)->state());
				Assert::assertNull(Server::get(GroupResourceScopeMapper::class)->forModule($uid, $module));
			}
			$action();
		} catch (Throwable $error) { $failure = $error; throw $error; }
		finally {
			try { Assert::assertTrue($group->delete()); Assert::assertFalse($groups->groupExists($uid)); }
			catch (Throwable $cleanup) {
				if ($failure === null) { throw $cleanup; }
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 group cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
		}
	}
}
