<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Routines;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Integration\{MeetingEventFacts, MeetingEventSupplement};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventExpander, EventRepository, ScopedCalendarAccess, SubscriptionStore};
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Reading\ListEventsHandler;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Platform\Meetings\LocalInstanceLink;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** A subscribed collection colliding with a foreign native id precedes a visible regular calendar. */
final class SubscriptionMeetingProof {
	public const FEED = '/remote.php/dav/calendars/alice/feed/';
	/** @var list<int> every numeric id sent to the regular store, including forbidden foreign id 7 */
	public array $regularIds = [];
	public ListEventsHandler $listing;
	public MeetingEventSupplement $supplement;
	public MeetingEventSupplement $withoutPort;

	/**
	 * @param TestCase $test owns native port doubles
	 * @param LocalInstanceLink $links existing local link parser
	 */
	public function __construct(TestCase $test, LocalInstanceLink $links) {
		$access = $test->getMockBuilder(ScopedCalendarAccess::class)->disableOriginalConstructor()->getMock();
		$feed = new Calendar(7, 'feed', 'Feed', 'alice', 'principals/users/alice', false, self::FEED, true);
		$access->method('visible')->willReturn([$feed, new Calendar(9, 'regular', 'Regular', 'alice', 'principals/users/alice', true, '/regular/')]);
		$access->method('resolve')->with('alice', self::FEED)->willReturn($feed);
		$regular = $test->getMockBuilder(CalendarStore::class)->getMock();
		$regular->method('eventUrisInRange')->willReturnCallback(function (int $id): array {
			$this->regularIds[] = $id;
			return $id === 7 ? ['foreign.ics', 'shift.ics'] : ['regular.ics'];
		});
		$regular->method('objects')->willReturnCallback(function (int $id): array {
			$this->regularIds[] = $id;
			return $id === 7 ? [self::row('feed', 'foreign-secret'), self::row('shift', 'foreign-shift')] : [self::row('regular', 'safe')];
		});
		$subscriptions = $test->getMockBuilder(SubscriptionStore::class)->getMock();
		$subscriptions->method('eventUrisInRange')->with(7)->willReturn(['feed.ics']);
		$subscriptions->method('objects')->with(7, ['feed.ics'])->willReturn([self::row('feed', 'untrusted-feed')]);
		$classify = new Classification();
		$events = new EventRepository($regular, $classify, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($test));
		$clock = $test->getMockBuilder(ITimeFactory::class)->getMock();
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-04-09T00:00:00Z'));
		$deps = [$access, $regular, $events, $classify, new EventExpander(), new EventMapper(), new DateInput(), $clock, new NullLogger()];
		$this->listing = new ListEventsHandler(...[...$deps, $subscriptions]);
		$this->supplement = new MeetingEventSupplement(...[...$deps, new MeetingEventFacts($links), $subscriptions]);
		$this->withoutPort = new MeetingEventSupplement(...[...$deps, new MeetingEventFacts($links)]);
	}

	/** @param string $uid event identity @param string $person participant/link bait @return array<string,mixed> native cache row */
	private static function row(string $uid, string $person): array {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:$uid\r\nSUMMARY:$uid\r\nDTSTART:20260409T100000Z\r\nDTEND:20260409T110000Z\r\nATTENDEE:mailto:$person@example.com\r\nURL:https://cloud.example/f/$person\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		return ['id' => 1, 'uri' => $uid . '.ics', 'data' => $ics, 'etag' => 'e', 'deleted' => false];
	}
}
