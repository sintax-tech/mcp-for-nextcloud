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
use OCA\Mcp\Access\Excluding\Events\{OccurrenceRecurrenceId, PersonalEventPointer, PersonalEventQuery, PersonalEventSelection, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\{NativePersonalOccurrenceCandidates, NativePersonalOccurrenceDescriptions};
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Owner-only native occurrence pages and exact descriptions preserve original identity without MCP policy filtering. */
final class NativePersonalOccurrenceCandidatesTest extends TestCase {
	/** @return void Page two is expanded in the native floating zone, with only typed selection and admitted labels. */
	public function testNativePageUsesExactSourceAndEchoesBoundedQuery(): void {
		$selection = $this->selection(2, 2);
		$snapshot = $this->snapshot();
		$before = $snapshot->calendar->serialize();
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->with('sharee', $selection)->willReturn($snapshot);
		$result = $this->service($source)->page('sharee', $selection);
		self::assertSame(['items', 'page', 'pageSize', 'hasMore'], array_keys($result));
		self::assertSame(2, $result['page']);
		self::assertSame(2, $result['pageSize']);
		self::assertTrue($result['hasMore']);
		self::assertCount(2, $result['items']);
		self::assertSame('2027-01-03T09:00:00-05:00', $result['items'][0]['start']);
		self::assertSame('2027-01-03T10:00:00-05:00', $result['items'][0]['end']);
		self::assertFalse($result['items'][0]['allDay']);
		self::assertSame($selection, $result['items'][0]['selection']->event);
		self::assertSame('instant:20270103T140000Z', $result['items'][0]['selection']->rid->key());
		foreach ($result['items'] as $item) self::assertSame(['selection', 'title', 'start', 'end', 'allDay'], array_keys($item));
		self::assertSame($before, $snapshot->calendar->serialize());
	}

	/** @return void All-day pages keep civil dates and the typed original DATE id. */
	public function testAllDayPageKeepsCivilDateAndExclusiveEnd(): void {
		$snapshot = $this->snapshot(true);
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturn($snapshot);
		$result = $this->service($source)->page('sharee', $this->selection(1, 2));
		self::assertSame('2027-01-01', $result['items'][0]['start']);
		self::assertSame('2027-01-02', $result['items'][0]['end']);
		self::assertTrue($result['items'][0]['allDay']);
		self::assertSame('date:20270101', $result['items'][0]['selection']->rid->key());
	}

	/** @return void A moved override is described through its original RID and exact GET, never a guessed RID-centred window. */
	public function testDescribeFindsMovedOverrideAndKeepsExactKeysWithoutTouchingSource(): void {
		$snapshot = $this->snapshot(false, true);
		$before = $snapshot->calendar->serialize();
		$pointer = new PersonalEventPointer('shared', 'event.ics');
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-01-02T14:00:00Z'));
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('readPointer')->with('sharee', $pointer, 'exact-uid')->willReturn($snapshot);
		$result = $this->service($source)->describe('sharee', [
			'moved' => ['uid' => 'exact-uid', 'rid' => $rid, 'pointer' => $pointer],
			'legacy' => ['uid' => 'exact-uid', 'rid' => $rid, 'pointer' => null],
		]);
		self::assertSame(['moved' => ['available' => true, 'title' => 'Moved owner title'], 'legacy' => ['available' => false]], $result);
		self::assertSame($before, $snapshot->calendar->serialize());
	}

	/** @return void Cancelled, absent and wrong-typed RIDs never borrow the master title. */
	public function testUnavailableOccurrencesReturnNoTitleOrCalendarName(): void {
		$pointer = new PersonalEventPointer('shared', 'event.ics');
		$snapshot = $this->snapshot(false, true);
		$events = $snapshot->calendar->select('VEVENT');
		$events[1]->STATUS = 'CANCELLED';
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('readPointer')->willReturn($snapshot);
		$result = $this->service($source)->describe('sharee', [
			'cancelled' => ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-01-02T14:00:00Z')), 'pointer' => $pointer],
			'wrong-type' => ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::date('20270101'), 'pointer' => $pointer],
			'absent' => ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::date('20270109'), 'pointer' => $pointer],
		]);
		self::assertSame(array_fill_keys(['cancelled', 'wrong-type', 'absent'], ['available' => false]), $result);
	}

	/** @return void A revoked or replaced exact object is absent, without using another UID search or the master title. */
	public function testUnreadableSelectionIsAbsentAndStaleDescriptionHasNoLabel(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willThrowException(new InvalidArgumentException('private native object'));
		$source->method('readPointer')->willThrowException(new InvalidArgumentException('private native object'));
		$service = $this->service($source);
		try {
			$service->page('sharee', $this->selection());
			self::fail('Unreadable native selection must be refused');
		} catch (InvalidArgumentException $error) {
			self::assertStringNotContainsString('private', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
		self::assertSame(['stale' => ['available' => false]], $service->describe('sharee', [
			'stale' => ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::date('20270101'), 'pointer' => new PersonalEventPointer('shared', 'event.ics')],
		]));
	}

	/** @return void Source failure is unavailable without content or partial labels. */
	public function testIndeterminateSourceCannotBecomeAnEmptyPageOrDescription(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willThrowException(new PolicyUnavailable('private native title'));
		$source->method('readPointer')->willThrowException(new PolicyUnavailable('private native title'));
		$service = $this->service($source);
		foreach (['page', 'describe'] as $method) {
			try {
				$argument = $method === 'page' ? $this->selection() : ['mark' => ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::date('20270101'), 'pointer' => new PersonalEventPointer('shared', 'event.ics')]];
				$service->$method('sharee', $argument);
				self::fail('Indeterminate native data must fail closed');
			} catch (PolicyUnavailable $error) {
				self::assertNull($error->getPrevious());
				self::assertStringNotContainsString('private', $error->getMessage());
			}
		}
	}

	/** @return void Session mismatches are refused even for empty descriptions and null legacy pointers. */
	public function testForeignSessionNeverReadsAnyContent(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('readPointer');
		$this->expectException(InvalidArgumentException::class);
		$this->service($source)->describe('another-actor', []);
	}

	/** @return void More than fifty marks are rejected before the first native GET. */
	public function testDescriptionBatchLimitIsValidatedBeforeReading(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('readPointer');
		$marks = [];
		for ($i = 0; $i < 51; ++$i) $marks['mark-' . $i] = ['uid' => 'exact-uid', 'rid' => OccurrenceRecurrenceId::date('20270101'), 'pointer' => null];
		$this->expectException(InvalidArgumentException::class);
		$this->service($source)->describe('sharee', $marks);
	}

	/** @return void Selecting an indeterminate floating object returns no guessed occurrences or private failure detail. */
	public function testIndeterminateFloatingObjectProducesAnUnavailablePage(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willThrowException(new \OCA\Mcp\Modules\Calendar\Integration\FloatingTimezoneUnavailable());
		$selection = $this->selection();
		self::assertSame(['items' => [], 'page' => 1, 'pageSize' => 50, 'hasMore' => false], $this->service($source)->page('sharee', $selection));
	}

	/** @param PersonalEventSource $source Only the fresh native GET boundary is mocked. @return NativePersonalOccurrenceCandidates Real native paging and identity projection. */
	private function service(PersonalEventSource $source): NativePersonalOccurrenceCandidates {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('sharee');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return new NativePersonalOccurrenceCandidates($source, new EventExpander(), new OccurrenceRecurrenceIdReader(),
			new NativePersonalOccurrenceDescriptions($source, $session, new EventExpander(), new OccurrenceRecurrenceIdReader()));
	}

	/** @param int $page Native occurrence page. @param int $size At most fifty. @return PersonalEventSelection Exact chosen series and bounded query. */
	private function selection(int $page = 1, int $size = 50): PersonalEventSelection {
		return new PersonalEventSelection('shared', 'event.ics', 'exact-uid', new PersonalEventQuery(
			new DateTimeImmutable('2027-01-01T00:00:00Z'), new DateTimeImmutable('2027-01-10T00:00:00Z'), $page, $size));
	}

	/** @param bool $allDay Civil-date scenario. @param bool $moved Original RID moved outside its original date. @return PersonalEventSnapshot Original native source and zone. */
	private function snapshot(bool $allDay = false, bool $moved = false): PersonalEventSnapshot {
		$dates = $allDay ? "DTSTART;VALUE=DATE:20270101\r\nDTEND;VALUE=DATE:20270102\r\n" : "DTSTART:20270101T090000\r\nDTEND:20270101T100000\r\n";
		$override = $moved ? "BEGIN:VEVENT\r\nUID:exact-uid\r\nRECURRENCE-ID:20270102T140000Z\r\nDTSTART:20270108T190000Z\r\nDTEND:20270108T200000Z\r\nSUMMARY:Moved owner title\r\nEND:VEVENT\r\n" : '';
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Personal occurrence//EN\r\nBEGIN:VEVENT\r\nUID:exact-uid\r\nDTSTAMP:20260101T000000Z\r\n$dates" . "SUMMARY:Owner title\r\nRRULE:FREQ=DAILY;COUNT=5\r\nEND:VEVENT\r\n$override" . "END:VCALENDAR\r\n";
		return new PersonalEventSnapshot('native-owner', Reader::read($ics), new DateTimeZone('America/New_York'));
	}
}
