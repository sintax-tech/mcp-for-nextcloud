<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\CalendarEventReference;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, CalendarStore, Classification, EventExpander, EventRepository, ScopedCalendarAccess, SubscriptionAccess, SubscriptionStore};
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Reading\{ListCalendarsHandler, ListEventsHandler};
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Same-number native rows must remain independent in tools, references and write admission. */
final class SubscriptionReadingTest extends TestCase {
	private const FEED = '/remote.php/dav/calendars/alice/feed/';
	private const OWN = '/remote.php/dav/calendars/alice/own/';
	private FakeCalendarStore $regular;
	private SubscriptionStore $subscriptions;
	private ScopedCalendarAccess $access;
	private EventRepository $events;
	private Classification $classification;
	private array $feedRow;

	/** Builds two distinct native collections whose numeric id and event UID deliberately coincide. */
	protected function setUp(): void {
		$this->regular = new FakeCalendarStore();
		$this->regular->addCalendar('principals/users/alice', 7, 'own', 'principals/users/alice');
		$this->regular->addObject(7, 'regular.ics', self::ics('Regular'));
		$this->subscriptions = $this->createMock(SubscriptionStore::class);
		$this->subscriptions->method('subscriptionsForPrincipal')->willReturn([
			['id' => 7, 'uri' => 'feed', 'displayName' => 'Feed', 'sourceHost' => null, 'lastUpdated' => null],
		]);
		$this->subscriptions->method('eventUrisInRange')->willReturn(['feed.ics']);
		$row = ['id' => 99, 'uri' => 'feed.ics', 'etag' => 'feed-etag', 'data' => self::ics('External'), 'deleted' => false];
		$this->feedRow = $row;
		$this->subscriptions->method('objects')->willReturnCallback(fn (): array => [$this->feedRow]);
		$this->subscriptions->method('objectByUid')->willReturn($row);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		$this->access = new ScopedCalendarAccess(new CalendarAccess($this->regular), $scope, new SubscriptionAccess($this->subscriptions, $grants, $scope), exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions());
		$this->classification = new Classification();
		$this->events = new EventRepository($this->regular, $this->classification, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($this));
	}

	/** @param string $title fixture title @return string serialized single event with a common UID */
	private static function ics(string $title): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:same\r\nSUMMARY:$title\r\nDTSTART:20260310T100000Z\r\nDTEND:20260310T110000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	/** @return ListEventsHandler production reader with independent native object ports */
	private function reader(): ListEventsHandler {
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-03-10T00:00:00Z'));
		return new ListEventsHandler($this->access, $this->regular, $this->events, $this->classification,
			new EventExpander(), new EventMapper(), new DateInput(), $clock, $this->createMock(LoggerInterface::class), $this->subscriptions);
	}

	/** Lists both identities while attaching trust and read-only fields only to the external collection. */
	public function testCalendarListingSeparatesSameId(): void {
		$rows = json_decode((new ListCalendarsHandler($this->access))->handle('alice', [])['content'][0]['text'], true);
		self::assertCount(2, $rows);
		self::assertArrayNotHasKey('subscription', $rows[0]);
		self::assertSame(self::FEED, $rows[1]['path']);
		self::assertTrue($rows[1]['readOnly']);
		self::assertSame('untrusted-third-party-cache', $rows[1]['provenance']);
	}

	/** The feed and regular collection each read their own same-UID event. */
	public function testEventListingAndSingleCalendarReadNeverCrossTables(): void {
		foreach ([self::FEED => 'External', self::OWN => 'Regular'] as $path => $title) {
			$result = $this->reader()->handle('alice', ['calendar' => $path, 'from' => '2026-03-10', 'to' => '2026-03-11']);
			$rows = json_decode($result['content'][0]['text'], true);
			self::assertCount(1, $rows);
			self::assertSame($title, $rows[0]['summary']);
			self::assertSame($path, $rows[0]['calendar']);
			self::assertSame($path === self::FEED, $rows[0]['subscription'] ?? false);
		}
	}

	/** Reference resolution uses the same typed route as the listing. */
	public function testReferenceNeverReadsRegularCalendarWithSameId(): void {
		$reader = new CalendarEventReference($this->access, $this->regular, $this->events, $this->classification, $this->subscriptions);
		self::assertSame('External', $reader->read('alice', self::FEED, 'same')->item['title']);
		self::assertSame('Regular', $reader->read('alice', self::OWN, 'same')->item['title']);
	}

	/** Every existing write draft resolves source and target with this admission check before DAV effects. */
	public function testSubscriptionCannotResolveAsWritable(): void {
		$this->expectException(CalendarException::class);
		$this->access->resolveWritable('alice', self::FEED);
	}

	/** A missing subscription port must never fall back to the ordinary store. */
	public function testMissingSubscriptionPortFailsClosed(): void {
		$reader = new CalendarEventReference($this->access, $this->regular, $this->events, $this->classification);
		$this->expectException(\LogicException::class);
		$reader->read('alice', self::FEED, 'same');
	}
	/** External series use the existing 500-occurrence cap rather than an unbounded feed expansion. */
	public function testExternalRecurrenceKeepsExpansionLimit(): void {
		$this->feedRow['data'] = str_replace('END:VEVENT', "RRULE:FREQ=HOURLY\r\nEND:VEVENT", self::ics('External'));
		$result = $this->reader()->handle('alice', ['calendar' => self::FEED, 'from' => '2026-03-10', 'to' => '2026-04-10']);
		self::assertTrue($result['isError']);
	}

	/** External calendars cannot bypass the existing maximum date window. */
	public function testExternalFeedKeeps366DayWindowLimit(): void {
		$result = $this->reader()->handle('alice', ['calendar' => self::FEED, 'from' => '2026-01-01', 'to' => '2027-01-03']);
		self::assertTrue($result['isError']);
	}

	/** Every Tasks consumer requests VTODO, which never admits VEVENT-only MCP subscriptions. */
	public function testTaskCalendarAccessCannotResolveSubscriptionAsRegularId(): void {
		self::assertSame([self::OWN], array_column($this->access->visible('alice', 'VTODO'), 'path'));
		$this->expectException(CalendarException::class);
		$this->access->resolve('alice', self::FEED, 'VTODO');
	}

}
