<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\{CalendarGrantFold, GrantFoldGate, GrantFoldRunner};
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Proves that the native upgrade applied the saved 1.5.0 policies and made their changes reviewable. */
final class CalendarFoldUpgradeProof {
	/** @return void Checks the baseline inputs, stored changes, admission and administrative notice. */
	public static function assertMigrated(): void {
		$before = UpgradeBaseline::forVersion('1.5.0')['calendarFold'];
		$base = CalendarFoldUpgradeFixture::BASE_WRITES;
		$deny = CalendarFoldUpgradeFixture::DENIES_SUBSCRIPTIONS;
		$noSeries = CalendarFoldUpgradeFixture::DENIES_RECURRENCE;
		$old = CalendarFoldUpgradeFixture::OLD_ONLY;
		$default = CalendarFoldUpgradeFixture::INHERITS_DEFAULT;
		$group = CalendarFoldUpgradeFixture::GROUP;

		// Prove the session installed and read a real 1.5 policy, including the old independent grants.
		Assert::assertTrue($before['effective'][$base]['read']);
		Assert::assertFalse($before['effective'][$base]['subscriptions']);
		Assert::assertFalse($before['configured'][$deny]['subscriptions']);
		Assert::assertFalse($before['configured'][$noSeries]['recurrence']);
		Assert::assertTrue($before['effective'][$deny]['read']);
		foreach (CalendarFoldUpgradeFixture::OLD_OPERATIONS as $operation) {
			Assert::assertTrue($before['effective'][$old][$operation], $operation);
		}
		Assert::assertContains('subscriptions', $before['group']['calendar']);
		Assert::assertContains('occurrence.delete', $before['group']['calendar']);

		$config = Server::get(IConfig::class);
		Assert::assertContains(CalendarGrantFold::ID, GrantFoldGate::applied($config) ?? []);
		Assert::assertNotContains('calendar', Server::get(GrantFoldGate::class)->blocked());
		$policy = Server::get(GrantPolicy::class);
		$expected = [
			$base => [true, true, true, false, true],
			$deny => [false, false, false, true, true],
			$noSeries => [true, false, false, false, false],
			$old => [true, false, false, false, false],
			$default => [true, false, false, false, false],
		];
		foreach ($expected as $uid => $allowed) {
			foreach (CalendarFoldUpgradeFixture::BASE_OPERATIONS as $index => $operation) {
				Assert::assertSame($allowed[$index], $policy->granted($uid, 'calendar', $operation), "$uid/$operation");
			}
			foreach (CalendarFoldUpgradeFixture::OLD_OPERATIONS as $operation) {
				Assert::assertSame('absent', $config->getUserValue($uid, 'mcp', 'grant_calendar_' . $operation, 'absent'), "$uid/$operation was removed");
			}
		}
		Assert::assertSame('0', $config->getUserValue($deny, 'mcp', 'grant_calendar_read'));
		$storedGroup = Server::get(GroupGrantsMapper::class)->forGroups([$group])[0];
		Assert::assertSame(['delete', 'move', 'read'], $storedGroup['grants']['calendar']);
		Assert::assertArrayNotHasKey('unknownGrants', $storedGroup);

		$notices = array_column(Server::get(ReviewNotices::class)->forAdmin(), null, 'id');
		$notice = $notices[GrantFoldRunner::NOTICE] ?? null;
		Assert::assertNotNull($notice, 'The admin can see the notice produced by the native upgrade');
		$changes = [];
		foreach ($notice['items'] as $item) {
			$changes[implode(':', [$item['scope'], $item['subject'], $item['module'], $item['operation'], $item['change']])] = $item;
		}
		Assert::assertSame('calendar.read.subscriptions', $changes['default::calendar:read:widened']['note'] ?? null);
		Assert::assertSame('calendar.read.subscriptions', $changes["user:$base:calendar:read:widened"]['note'] ?? null);
		Assert::assertSame('calendar.create.series', $changes["user:$base:calendar:create:widened"]['note'] ?? null);
		Assert::assertSame('calendar.edit.series', $changes["user:$base:calendar:edit:widened"]['note'] ?? null);
		Assert::assertSame('calendar.delete.occurrences', $changes["user:$base:calendar:delete:widened"]['note'] ?? null);
		Assert::assertSame(['subscriptions'], $changes["user:$deny:calendar:read:lost"]['missing'] ?? null);
		Assert::assertNull($changes["user:$deny:calendar:read:lost"]['note']);
		Assert::assertArrayHasKey("user:$old:calendar:edit:absorbed", $changes);
		foreach (['create', 'edit', 'delete'] as $operation) {
			Assert::assertSame('0', $config->getUserValue($noSeries, 'mcp', 'grant_calendar_' . $operation));
			Assert::assertSame(['recurrence'], $changes["user:$noSeries:calendar:$operation:lost"]['missing'] ?? null);
			Assert::assertNull($changes["user:$noSeries:calendar:$operation:lost"]['note']);
		}
	}
}
