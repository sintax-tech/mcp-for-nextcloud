<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Natalie Boedecker <git@boedecker.dev>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Integration\DavCalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Modules\Calendar\NativeCalendarsAdapter;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Subscribed calendars (external iCalendar feeds): listed read-only for the event tools under a negative id, their
 * cached events read under the subscription calendar type, never writable, and kept out of the resource scope.
 */
final class SubscribedCalendarsTest extends TestCase {
	private const ALICE = 'principals/users/alice';
	private const FEED = '/remote.php/dav/calendars/alice/feed/';

	private FakeCalendarStore $store;
	private CalendarAccess $access;

	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php';
	}

	protected function setUp(): void {
		$this->store = new FakeCalendarStore();
		$this->store->addCalendar(self::ALICE, 4, 'personal', self::ALICE, ['name' => 'Personal']);
		$this->store->addSubscription(self::ALICE, 4, 'feed', 'Class Feed');
		$this->access = new CalendarAccess($this->store);
	}

	public function testASubscriptionIsListedReadOnlyUnderANegativeIdAfterTheCalendars(): void {
		$calendars = $this->access->visible('alice');
		self::assertSame(['Personal', 'Class Feed'], array_map(static fn ($c): string => $c->name, $calendars));
		$feed = $calendars[1];
		self::assertSame(-4, $feed->id);
		self::assertSame('feed', $feed->uri);
		self::assertSame('alice', $feed->ownerId);
		self::assertFalse($feed->writable);
		self::assertSame(self::FEED, $feed->path);
		// The calendar with the same backend number stays its own: ids never collide.
		self::assertSame(4, $calendars[0]->id);
	}

	public function testASubscriptionResolvesForReadingAndIsRefusedForWriting(): void {
		self::assertSame(-4, $this->access->resolve('alice', self::FEED)->id);
		$this->expectExceptionObject(CalendarException::forbidden());
		$this->access->resolveWritable('alice', self::FEED);
	}

	public function testTheTaskToolsDoNotSeeSubscriptions(): void {
		self::assertSame(['Personal'], array_map(static fn ($c): string => $c->name, $this->access->visible('alice', 'VTODO')));
	}

	public function testASubscriptionWhoseUriACalendarTakesIsLeftOut(): void {
		$this->store->addSubscription(self::ALICE, 9, 'personal', 'Shadow');
		self::assertSame(['Personal', 'Class Feed'], array_map(static fn ($c): string => $c->name, $this->access->visible('alice')));
		self::assertSame(4, $this->access->resolve('alice', '/remote.php/dav/calendars/alice/personal/')->id);
	}

	public function testAnotherUsersSubscriptionsAreNotListed(): void {
		$this->store->addSubscription('principals/users/bob', 5, 'bobs-feed', 'Bob Feed');
		self::assertNotContains('Bob Feed', array_map(static fn ($c): string => $c->name, $this->access->visible('alice')));
	}

	public function testTheResourceScopeEnumerationLeavesSubscriptionsOut(): void {
		$listed = (new NativeCalendarsAdapter($this->access))->visible('alice', 'VEVENT');
		self::assertSame([4], array_map(static fn ($c): int => $c->id, $listed));
	}

	public function testTheStoreListsSubscriptionsFromTheBackend(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->expects($this->once())->method('getSubscriptionsForUser')->with(self::ALICE)->willReturn([
			['id' => '4', 'uri' => 'feed', '{DAV:}displayname' => 'Class Feed', 'source' => 'https://example.com/f.ics'],
			['id' => 3, 'uri' => 'unnamed'],
		]);
		self::assertSame([
			['id' => 4, 'uri' => 'feed', 'displayName' => 'Class Feed'],
			['id' => 3, 'uri' => 'unnamed', 'displayName' => 'unnamed'],
		], $this->storeWith($backend)->subscriptionsForPrincipal(self::ALICE));
	}

	public function testTheStoreReadsASubscriptionsEventsUnderTheSubscriptionType(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->expects($this->once())->method('calendarQuery')->with(4, $this->anything(), 1)->willReturn(['a.ics']);
		$backend->expects($this->once())->method('getMultipleCalendarObjects')->with(4, ['a.ics'], 1)
			->willReturn([['id' => 7, 'uri' => 'a.ics', 'etag' => '"e"', 'calendardata' => 'ICS']]);
		$store = $this->storeWith($backend);
		$from = new \DateTimeImmutable('2026-12-01T00:00:00Z');
		$uris = $store->eventUrisInRange(-4, $from, $from->modify('+7 days'));
		self::assertSame([['id' => 7, 'uri' => 'a.ics', 'etag' => '"e"', 'data' => 'ICS', 'deleted' => false]], $store->objects(-4, $uris));
	}

	public function testTheStoreKeepsRegularCalendarsUnderTheCalendarType(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->expects($this->once())->method('calendarQuery')->with(4, $this->anything(), 0)->willReturn([]);
		$from = new \DateTimeImmutable('2026-12-01T00:00:00Z');
		self::assertSame([], $this->storeWith($backend)->eventUrisInRange(4, $from, $from->modify('+7 days')));
	}

	public function testTheFreshRowOfASubscriptionQueriesItsIdAndType(): void {
		$wheres = [];
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(static fn ($a, $b): string => "$a=$b");
		$expr->method('isNull')->willReturnCallback(static fn ($a): string => "$a IS NULL");
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetch')->willReturn(false);
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($v): string => ':' . $v);
		foreach (['select', 'from', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		foreach (['where', 'andWhere'] as $method) {
			$qb->method($method)->willReturnCallback(function ($c) use (&$wheres, $qb) {
				$wheres[] = $c;
				return $qb;
			});
		}
		$qb->method('executeQuery')->willReturn($result);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[IDBConnection::class, $db]]);
		self::assertNull((new DavCalendarStore($container))->objectByUid(-4, 'uid-1', 'VEVENT'));
		self::assertSame(['calendarid=:4', 'uid=:uid-1', 'calendartype=:1', 'deleted_at IS NULL', 'componenttype=:VEVENT'], $wheres);
	}

	/**
	 * @param \OCA\DAV\CalDAV\CalDavBackend $backend backend mock
	 */
	private function storeWith(object $backend): DavCalendarStore {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([['OCA\DAV\CalDAV\CalDavBackend', $backend]]);
		return new DavCalendarStore($container);
	}
}
