<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\DavSubscriptionStore;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Verifies every native cache access uses the subscription type and the supported native row shape. */
final class SubscriptionNativeCacheTest extends TestCase {
	/** Loads the supported DAV surface used by the existing calendar adapter tests. */
	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php';
	}

	/** UID lookup narrows the cache by subscription type and component before the native object read. */
	public function testSingleUidReadUsesSubscriptionTypeAndComponent(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->expects(self::once())->method('getCalendarObject')->with(7, 'same.ics', 1)->willReturn(
			['id' => 8, 'uri' => 'same.ics', 'etag' => 'e', 'calendardata' => 'ICS', 'component' => 'vevent']);
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$conditions = [];
		$expr->method('eq')->willReturnCallback(static function ($column, $value) use (&$conditions): string { $conditions[$column] = $value; return 'condition'; });
		$expr->method('isNull')->with('deleted_at')->willReturn('live');
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetch')->willReturn(['uri' => 'same.ics']);
		$result->expects(self::once())->method('closeCursor');
		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($value) => (string)$value);
		foreach (['select', 'from', 'where', 'andWhere', 'setMaxResults'] as $method) { $qb->method($method)->willReturnSelf(); }
		$qb->method('executeQuery')->willReturn($result);
		$db = $this->createMock(\OCP\IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[\OCA\DAV\CalDAV\CalDavBackend::class, $backend], [\OCP\IDBConnection::class, $db]]);
		self::assertSame('ICS', (new DavSubscriptionStore($container))->objectByUid(7, 'same', 'VEVENT')['data']);
		self::assertSame(['calendarid' => '7', 'uid' => 'same', 'componenttype' => 'VEVENT', 'calendartype' => '1'], $conditions);
	}

	/** Empty URI lists never touch native cache; populated lists use subscription type, including range lookup. */
	public function testRangeAndMultipleObjectsNeverUseRegularCalendarCache(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->expects(self::once())->method('calendarQuery')->with(7, self::isType('array'), 1)->willReturn(['same.ics']);
		$backend->expects(self::once())->method('getMultipleCalendarObjects')->with(7, ['same.ics'], 1)->willReturn([
			['id' => 8, 'uri' => 'same.ics', 'etag' => 'e', 'calendardata' => 'ICS'],
		]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($backend);
		$store = new DavSubscriptionStore($container);
		self::assertSame([], $store->objects(7, []));
		$uris = $store->eventUrisInRange(7, new \DateTimeImmutable('2026-03-10'), new \DateTimeImmutable('2026-03-11'));
		self::assertSame('ICS', $store->objects(7, $uris)[0]['data']);
	}

	/** Pinned NextcloudApi fixtures cover the exact native positions used by this adapter. */
	public function testSupportedFixturesHaveSubscriptionMethodsAndTypes(): void {
		foreach (['34', '35'] as $major) {
			$fixture = require __DIR__ . '/../../../fixtures/nextcloud-api/' . $major . '.php';
			$surface = $fixture['classes']['OCA\\DAV\\CalDAV\\CalDavBackend'];
			self::assertSame(['principalUri'], $surface['methods']['getSubscriptionsForUser']);
			self::assertSame(['calendarId', 'filters', 'calendarType?'], $surface['methods']['calendarQuery']);
			self::assertSame(['calendarId', 'uris', 'calendarType?'], $surface['methods']['getMultipleCalendarObjects']);
			self::assertSame(['calendarId', 'objectUri', 'calendarType?'], $surface['methods']['getCalendarObject']);
			self::assertContains('CALENDAR_TYPE_SUBSCRIPTION', $surface['constants']);
		}
	}
}
