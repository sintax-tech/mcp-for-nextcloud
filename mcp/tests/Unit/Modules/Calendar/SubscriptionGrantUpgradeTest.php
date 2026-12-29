<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\CalendarGrantFold;
use OCA\Mcp\Access\Grants\Migration\DeckCommentsGrantFold;
use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFolds;
use OCA\Mcp\Tests\Unit\Access\Grants\Migration\GrantFoldRig;
use PHPUnit\Framework\TestCase;

/** PM-74 applies the final Calendar grants to stored individual and group policies of 1.5.0. */
final class SubscriptionGrantUpgradeTest extends TestCase {
	public function testFreshInstallStartsWithReadOnlyAndNoMigrationNotice(): void {
		$rig = new GrantFoldRig($this);
		$rig->runner->markInstalled(GrantFolds::all());
		self::assertTrue(GrantPolicy::defaultGranted('calendar', 'read'));
		foreach (['create', 'edit', 'delete', 'external_guests'] as $operation) {
			self::assertFalse(GrantPolicy::defaultGranted('calendar', $operation));
		}
		foreach (['subscriptions', 'recurrence', 'occurrence.edit', 'occurrence.delete', 'series.split'] as $operation) {
			self::assertFalse(GrantPolicy::inCatalog('calendar', $operation));
		}
		self::assertNull($rig->notices->get(GrantFoldRunner::NOTICE));
	}

	public function testUpgradePreservesBaseWritesAndReadWithExplicitSubscriptionDenials(): void {
		$rig = new GrantFoldRig($this);
		$rig->data->user['ana']['mcp'] = ['grant_calendar_read' => '1', 'grant_calendar_edit' => '1',
			'grant_calendar_delete' => '1', 'grant_calendar_create' => '1'];
		$rig->data->user['bia']['mcp'] = ['grant_calendar_subscriptions' => '1', 'grant_calendar_occurrence.delete' => '1'];
		$rig->data->user['caio']['mcp'] = ['grant_calendar_subscriptions' => '0'];
		$rig->data->user['fabi']['mcp'] = ['grant_calendar_edit' => '1', 'grant_calendar_delete' => '1',
			'grant_calendar_create' => '1', 'grant_calendar_recurrence' => '0'];
		$rig->group('readers', ['calendar' => ['read']], ['dani']);
		$rig->group('feed-readers', ['calendar' => ['read', 'subscriptions']], ['eva']);
		$rig->data->user['eva']['mcp'] = ['grant_calendar_subscriptions' => '0'];
		$rig->group('editors', ['calendar' => ['edit', 'series.split', 'recurrence']], []);

		self::assertSame([CalendarGrantFold::ID, '1.6.0-mail', FilesGrantFold::ID, DeckCommentsGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\FormsSettingsGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\DeckShareGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\FormsShareGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\DeckBoardsGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\FormsLinkGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\TablesDeleteGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\FormsDeleteGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\TablesAppsGrantFold::ID, \OCA\Mcp\Access\Grants\Migration\TablesImportGrantFold::ID], $rig->runner->run(GrantFolds::all()));
		self::assertSame(['grant_calendar_create' => '1', 'grant_calendar_delete' => '1', 'grant_calendar_edit' => '1',
			'grant_calendar_read' => '1'], $rig->values('ana'));
		self::assertSame([], $rig->values('bia'));
		self::assertSame(['grant_calendar_read' => '0'], $rig->values('caio'));
		self::assertSame([], $rig->values('dani'));
		self::assertSame(['grant_calendar_read' => '0'], $rig->values('eva'));
		self::assertSame(['grant_calendar_create' => '0', 'grant_calendar_delete' => '0', 'grant_calendar_edit' => '0'], $rig->values('fabi'));
		self::assertSame(['calendar' => ['read']], $rig->rows('readers'));
		self::assertSame(['calendar' => ['edit']], $rig->rows('editors'));
		$review = $rig->notices->get(GrantFoldRunner::NOTICE)['items'] ?? [];
		$review = array_filter($review, static fn (array $item): bool => $item['module'] === 'calendar');
		$changes = array_map(static fn (array $item): string => implode(':', [$item['scope'], $item['subject'], $item['operation'], $item['change']]), $review);
		foreach (['default::read:widened', 'group:readers:read:widened', 'user:caio:read:lost', 'user:eva:read:lost', 'user:ana:read:widened', 'user:ana:edit:widened',
			'user:ana:create:widened', 'user:ana:delete:widened', 'user:bia:delete:absorbed',
			'user:fabi:create:lost', 'user:fabi:edit:lost', 'user:fabi:delete:lost'] as $expected) {
			self::assertContains($expected, $changes);
		}
	}
}
