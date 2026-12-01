<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleIdentity, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;
use OCA\Mcp\Modules\Calendar\CalendarEventReference;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Integration\{MeetingEventFacts, MeetingEventSupplement};
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventExpander, EventRepository};
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Scheduling\CollisionCheck;
use OCA\Mcp\Platform\Meetings\LocalInstanceLink;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IConfig, IURLGenerator};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** References, collision summaries/counts and meeting enrichment must use the same complete Calendar item policy. */
final class CalendarAncillaryExclusionsTest extends TestCase {
	private const PATH = '/remote.php/dav/calendars/alice/personal/';

	/** @return void A whole-object reference is unavailable when its series or any applicable occurrence is protected. */
	public function testWholeObjectReferenceCannotExposeProtectedContent(): void {
		foreach ([EventExclusionIdentity::personal('alice', 'uid'), new OccurrenceExclusionIdentity(
			EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-01-01T10:00:00Z')))] as $identity) {
			[$store, $repository, $access] = $this->scene($identity);
			$result = (new CalendarEventReference($access, $store, $repository, new Classification()))->read('alice', self::PATH, 'uid');
			self::assertNull($result->item);
			self::assertNull($result->failure, 'Protection is answered exactly like a missing reference');
		}
	}

	/** @return void Excluded collisions contribute neither private metadata nor the count of additional overlaps. */
	public function testProtectedOccurrenceDoesNotEnterCollisionItemsOrMore(): void {
		[$store, $repository, $access] = $this->scene(new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'),
			OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-01-01T10:00:00Z'))));
		$calendar = $access->resolve('alice', self::PATH);
		$checker = new CollisionCheck($store, $repository, new Classification(), new EventExpander(), new NullLogger());
		self::assertSame(['items' => [], 'more' => 0], $checker->find($calendar, 'alice', new DateTimeImmutable('2026-01-01T10:00:00Z'), new DateTimeImmutable('2026-01-01T11:00:00Z'), false));
	}

	/** @return void Meeting enrichment cannot recover attendees/links of content the current Calendar item policy excludes. */
	public function testMeetingSupplementDoesNotRestorePrivatePeopleOrLinks(): void {
		[$store, $repository, $access] = $this->scene(EventExclusionIdentity::personal('alice', 'uid'));
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-01-01T00:00:00Z'));
		$links = new LocalInstanceLink($this->createMock(IURLGenerator::class), $this->createMock(IConfig::class));
		$supplement = new MeetingEventSupplement($access, $store, $repository, new Classification(), new EventExpander(), new EventMapper(),
			new DateInput(), $clock, new NullLogger(), new MeetingEventFacts($links));
		$input = SchemaBuilder::result([['uid' => 'uid', 'start' => '2026-01-01T10:00:00.000Z', 'calendar' => self::PATH]]);
		$result = $supplement->apply('alice', ['from' => '2026-01-01', 'to' => '2026-01-02'], $input);
		self::assertSame($input, $result);
		self::assertStringNotContainsString('secret@example.test', json_encode($result));
		self::assertStringNotContainsString('/f/secret', json_encode($result));
	}

	/** @return void Activity reuses the real filtered Calendar reference and cannot reconstruct a hidden title or URL. */
	public function testActivityConsumerDoesNotRestoreAnExcludedCalendarReference(): void {
		$grants = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$guests = $this->createMock(\OCA\Mcp\Access\Guests\GuestRestrictions::class); $guests->method('allowsApp')->willReturn(true);
		$apps = $this->createMock(\OCP\App\IAppManager::class); $apps->method('isEnabledForUser')->willReturn(true);
		$user = $this->createMock(\OCP\IUser::class); $user->method('getUID')->willReturn('alice');
		$session = $this->createMock(\OCP\IUserSession::class); $session->method('getUser')->willReturn($user);
		$origin = new \OCA\Mcp\Modules\Activity\Reading\ActivityOriginAccess($grants, $guests, $apps, $session);
		foreach ([EventExclusionIdentity::personal('alice', 'uid'), new OccurrenceExclusionIdentity(
			EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::date('20260101'))] as $identity) {
			[$store, $repository, $access] = $this->scene($identity);
			$reference = new CalendarEventReference($access, $store, $repository, new Classification());
			$urls = $this->createMock(IURLGenerator::class);
			$urls->expects(self::never())->method('getWebroot'); $urls->expects(self::never())->method('getAbsoluteURL');
			$consumer = new \OCA\Mcp\Modules\Activity\Reading\ActivityCalendarReferences($origin, $access, $reference, $urls);
			self::assertNull($consumer->project(new \OCA\Mcp\Modules\Activity\Reading\ActivityReferenceView('alice', null), 1, 'uid'));
		}
	}

	/** @param EventRuleIdentity $identity Complete series/occurrence rule. @return array Shared real Calendar parsing/expansion with only native storage doubled. */
	private function scene(EventRuleIdentity $identity): array {
		$store = new FakeCalendarStore();
		$store->addCalendar('principals/users/alice', 1, 'personal', 'principals/users/alice');
		$store->addObject(1, 'event.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nSUMMARY:Private title\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nATTENDEE:mailto:secret@example.test\r\nURL:https://cloud.example/f/secret\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		$repository = new EventRepository($store, new Classification(), EventRuleDoubles::fromRaw($this, static fn () => $raw));
		return [$store, $repository, ScopeStub::access($store)];
	}
}
