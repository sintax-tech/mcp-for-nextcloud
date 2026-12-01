<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventQuery, PersonalEventSelection, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\{NativePersonalEventCandidates, NativePersonalEventDescriptions};
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Platform\Dav\Calendar;
use OCP\Calendar\{ICalendar, IManager};
use OCP\{Constants, IUser, IUserSession};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Personal series selection paginates content at the native collection and reopens only those exact hits. */
final class NativePersonalEventCandidatesTest extends TestCase {
	/** @return void Metadata enumeration has no content search and presents fifty entries with an opaque cursor. */
	public function testCalendarMetadataPagesContainOnlyNativeReadableEventCollections(): void {
		$native = $this->createMock(CalendarAccess::class);
		$metadata = $calendars = [];
		foreach (range(0, 50) as $i) {
			$uri = sprintf('calendar-%02d', $i);
			$metadata[] = new Calendar($i + 1, $uri, $uri, 'alice', 'principals/users/alice', true, '/' . $uri);
			$calendars[] = $this->calendar($uri);
		}
		$native->method('visible')->with('alice', 'VEVENT')->willReturn($metadata);
		$tasksOnly = $this->calendar('tasks-only'); $tasksOnly->expects(self::never())->method('search');
		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->with('principals/users/alice', [])->willReturn([...$calendars, $tasksOnly]);
		$source = $this->createMock(PersonalEventSource::class); $source->expects(self::never())->method('read');
		$picker = $this->picker($manager, $native, $source);
		$first = $picker->calendars('alice', null);
		self::assertCount(50, $first['items']); self::assertNotNull($first['nextCursor']);
		self::assertSame(['calendarUri' => 'calendar-00', 'name' => 'calendar-00'], $first['items'][0]);
		$last = $picker->calendars('alice', $first['nextCursor']);
		self::assertSame([['calendarUri' => 'calendar-50', 'name' => 'calendar-50']], $last['items']);
		self::assertNull($last['nextCursor']);
	}

	/** @return void Exactly one source query receives window, limit and offset; title and recurrence use the original GET. */
	public function testSearchIsBoundedAtOneNativeCollectionAndUsesExactFreshHits(): void {
		$query = new PersonalEventQuery(new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-03T00:00:00Z'), 3, 2, 'original');
		$calendar = $this->calendar('shared');
		$calendar->expects(self::once())->method('search')->with('original', ['SUMMARY'],
			['timerange' => ['start' => $query->from, 'end' => $query->to], 'types' => ['VEVENT']], 2, 4)->willReturn([
			$this->hit('uid-a', 'a.ics'), $this->hit('uid-b', 'b.ics'),
		]);
		[$manager, $native] = $this->metadata($calendar);
		$source = $this->createMock(PersonalEventSource::class);
		$seen = [];
		$source->expects(self::exactly(2))->method('read')->willReturnCallback(function (string $actor, PersonalEventSelection $selection) use (&$seen, $query): PersonalEventSnapshot {
			self::assertSame('alice', $actor); self::assertSame('shared', $selection->calendarUri); self::assertSame($query, $selection->query);
			$seen[] = $selection->objectUri;
			return $this->snapshot($selection->uid, 'fresh original', true);
		});
		$result = $this->picker($manager, $native, $source)->page('alice', 'shared', $query);
		self::assertSame(['a.ics', 'b.ics'], $seen); self::assertTrue($result['hasMore']);
		self::assertSame(['uid' => 'uid-a', 'objectUri' => 'a.ics', 'title' => 'fresh original', 'start' => '2026-12-01T12:00:00+00:00', 'recurring' => true], $result['items'][0]);
	}

	/** @return void One unreadable floating zone is omitted without failing the independent valid native candidate. */
	public function testPickerOmitsOnlyTheItemWithIndeterminateFloatingZone(): void {
		$calendar = $this->calendar('shared'); $calendar->method('search')->willReturn([$this->hit('bad', 'bad.ics'), $this->hit('good', 'good.ics')]);
		[$manager, $native] = $this->metadata($calendar);
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturnCallback(function ($actor, $selection): PersonalEventSnapshot {
			if ($selection->uid === 'bad') throw new \OCA\Mcp\Modules\Calendar\Integration\FloatingTimezoneUnavailable();
			return $this->snapshot('good', 'Valid title');
		});
		$result = $this->picker($manager, $native, $source)->page('alice', 'shared', $this->query());
		self::assertSame(['good'], array_column($result['items'], 'uid'));
	}

	/** @return void Inaccessible and absent collections are identical and never perform a content search. */
	public function testDeniedAndMissingCollectionAreUniformBeforeContent(): void {
		foreach ([0, Constants::PERMISSION_READ] as $permissions) {
			$calendar = $this->calendar('shared', $permissions); $calendar->expects(self::never())->method('search');
			[$manager, $native] = $this->metadata($calendar, $permissions !== 0 ? [] : null);
			try { $this->picker($manager, $native, $this->createMock(PersonalEventSource::class))->page('alice', 'shared', $this->query()); self::fail('Unreadable collection accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event selection unavailable', $error->getMessage()); self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void Stale, denied and UID-replaced native hits all refuse the whole page without a partial title list. */
	public function testStaleDeniedAndReplacedHitsAreUniform(): void {
		foreach (['missing', 'denied', 'replaced'] as $mode) {
			$calendar = $this->calendar('shared'); $calendar->method('search')->willReturn([$this->hit('uid', 'event.ics')]);
			[$manager, $native] = $this->metadata($calendar);
			$source = $this->createMock(PersonalEventSource::class);
			if ($mode === 'replaced') { $source->method('read')->willReturn($this->snapshot('other-uid')); }
			else { $source->method('read')->willThrowException(new InvalidArgumentException('private ' . $mode)); }
			try { $this->picker($manager, $native, $source)->page('alice', 'shared', $this->query()); self::fail('Stale hit accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event selection unavailable', $error->getMessage()); self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void Unknown source data/errors never become an empty page or expose the native error chain. */
	public function testIndeterminateSearchFailsClosed(): void {
		$calendar = $this->calendar('shared'); $calendar->method('search')->willThrowException(new \RuntimeException('private uid/title'));
		[$manager, $native] = $this->metadata($calendar);
		try { $this->picker($manager, $native, $this->createMock(PersonalEventSource::class))->page('alice', 'shared', $this->query()); self::fail('Search failure became empty'); }
		catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); self::assertStringNotContainsString('private', $error->getMessage()); }
	}

	/** @return void The actor is independently checked before even metadata reads, and cursor input never drives a content search. */
	public function testForeignActorAndInvalidCursorAreRejectedBeforeMetadata(): void {
		$manager = $this->createMock(IManager::class); $manager->expects(self::never())->method('getCalendarsForPrincipal');
		$native = $this->createMock(CalendarAccess::class); $native->expects(self::never())->method('visible');
		$picker = $this->picker($manager, $native, $this->createMock(PersonalEventSource::class));
		foreach ([['bob', null], ['alice', 'not-a-cursor']] as [$actor, $cursor]) {
			try { $picker->calendars($actor, $cursor); self::fail('Foreign actor or cursor accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event selection unavailable', $error->getMessage()); }
		}
	}

	/** @param IManager $manager Native manager. @param CalendarAccess $native Unfiltered native metadata. @param PersonalEventSource $source Exact GET.
	 * @return NativePersonalEventCandidates Real picker with no MCP grants/scopes/policy dependency.
	 */
	private function picker(IManager $manager, CalendarAccess $native, PersonalEventSource $source): NativePersonalEventCandidates {
		$user = $this->createMock(IUser::class); $user->method('getUID')->willReturn('alice'); $user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class); $session->method('getUser')->willReturn($user);
		return new NativePersonalEventCandidates($manager, $native, $source, new NativePersonalEventDescriptions($source, $session), $session);
	}

	/** @param string $uri Exact native URI. @param int $permissions Native read bits. @return ICalendar Native collection, no content read by enumeration. */
	private function calendar(string $uri, int $permissions = Constants::PERMISSION_READ): ICalendar {
		$calendar = $this->createMock(ICalendar::class); $calendar->method('getUri')->willReturn($uri); $calendar->method('getDisplayName')->willReturn($uri);
		$calendar->method('getPermissions')->willReturn($permissions); return $calendar;
	}

	/** @param ICalendar $calendar Chosen native collection. @param array|null $visible Optional native metadata override. @return array{IManager,CalendarAccess} No MCP filtering. */
	private function metadata(ICalendar $calendar, ?array $visible = null): array {
		$manager = $this->createMock(IManager::class); $manager->method('getCalendarsForPrincipal')->with('principals/users/alice', ['shared'])->willReturn([$calendar]);
		$native = $this->createMock(CalendarAccess::class); $native->method('visible')->with('alice', 'VEVENT')->willReturn($visible ?? [new Calendar(1, 'shared', 'Shared', 'owner', 'principals/users/owner', false, '/shared/')]);
		return [$manager, $native];
	}

	/** @return PersonalEventQuery Native bounded request. */
	private function query(): PersonalEventQuery { return new PersonalEventQuery(new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z')); }
	/** @param string $uid Native exact UID. @param string $uri Native exact object URI. @return array Official transformed/expanded search row, not original ICS. */
	private function hit(string $uid, string $uri): array { return ['uid' => $uid, 'uri' => $uri, 'type' => 'VEVENT', 'objects' => [['DTSTART' => [new DateTimeImmutable('2026-12-01T12:00:00Z'), []]]]]; }
	/** @param string $uid Exact original UID. @param string $title Fresh original title. @param bool $recurring Native master RRULE present. @return PersonalEventSnapshot Authorized original. */
	private function snapshot(string $uid, string $title = 'fresh', bool $recurring = false): PersonalEventSnapshot {
		$rule = $recurring ? "RRULE:FREQ=DAILY;COUNT=2\r\n" : '';
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:20261201T120000Z\r\nSUMMARY:$title\r\n" . $rule . "END:VEVENT\r\nEND:VCALENDAR\r\n");
		return new PersonalEventSnapshot('owner', $calendar, new DateTimeZone('UTC'));
	}
}
