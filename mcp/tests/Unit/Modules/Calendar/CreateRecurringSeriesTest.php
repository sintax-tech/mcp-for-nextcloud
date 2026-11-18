<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarPlanRenderer;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * calendar_create_event with `recurrence`: refused without calendar.recurrence (on the plan and again on the confirmed
 * call), a single event unchanged without it, and with it one PUT of a series that keeps attendees, reminders and the
 * zone, whose plan lists only the first occurrences and whose receipt is read back from the stored object.
 */
final class CreateRecurringSeriesTest extends CalendarTestCase {
	/** Arguments of a weekly meeting on Mondays and Wednesdays in São Paulo, six times, the second Monday left out. */
	private const WEEKLY = [
		'calendar' => self::PERSONAL, 'summary' => 'Treino', 'start' => '2026-03-16T09:00:00-03:00', 'end' => '2026-03-16T10:00:00-03:00',
		'timeZone' => 'America/Sao_Paulo', 'attendees' => ['bob'], 'alarms' => [['minutesBefore' => 15]],
		'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO', 'WE'], 'count' => 6, 'exceptDates' => ['2026-03-23T09:00:00-03:00']],
	];

	/**
	 * @return void without `recurrence` the event stays a single one and needs no new grant
	 */
	public function testSingleEventIsUnchangedWithoutRecurrence(): void {
		$item = self::json($this->call('calendar_create_event', array_diff_key(self::WEEKLY, ['recurrence' => true])));
		$event = $this->written();
		self::assertFalse(isset($event->RRULE) || isset($event->RDATE) || isset($event->EXDATE));
		self::assertArrayNotHasKey('recurrence', $item);
	}

	/**
	 * @return void without calendar.recurrence the plan and the confirmed call are refused and nothing is written
	 */
	public function testRecurrenceWithoutTheGrantIsRefused(): void {
		self::assertToolError($this->call('calendar_create_event', self::WEEKLY), ArgumentGrants::message('recurrence', 'calendar.recurrence'));
		try {
			$this->module->preview('calendar_create_event', self::WEEKLY, 'alice');
			self::fail('The plan of a series was produced without calendar.recurrence');
		} catch (CalendarException $refusal) {
			self::assertSame(ArgumentGrants::message('recurrence', 'calendar.recurrence'), $refusal->getMessage());
		}
		$this->assertNoWrites();
	}

	/** @return iterable<string, array{array<string, mixed>}> the plan and the confirmed call through the registry */
	public static function registryPhases(): iterable {
		yield 'plan' => [[]];
		yield 'confirmed call' => [['confirm' => true]];
	}

	/**
	 * @param array<string, mixed> $phase extra argument of the phase
	 * @return void through the public path, an invalid recurrence without the grant reads the refusal of the grant, never a
	 *              validation error, and an unreadable grant is unavailable, never an allow
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('registryPhases')]
	public function testRegistryAdmitsRecurrenceBeforeValidatingIt(array $phase): void {
		$invalid = ['recurrence' => ['count' => 0]] + self::WEEKLY + $phase;
		$result = $this->registry->call('calendar_create_event', $invalid, 'alice');
		self::assertTrue($result['isError'] ?? false);
		self::assertSame(ArgumentGrants::message('recurrence', 'calendar.recurrence'), $result['content'][0]['text']);
		$this->recurrenceUnreadable = true;
		try {
			$this->registry->call('calendar_create_event', $invalid, 'alice');
			self::fail('An unreadable grant admitted the recurrence');
		} catch (\OCA\Mcp\Access\Policy\PolicyUnavailable) {
			$this->assertNoWrites();
		}
		$this->recurrenceUnreadable = false;
		$this->recurrenceGrants = ['recurrence'];
		$this->expectException(\InvalidArgumentException::class);
		$this->registry->call('calendar_create_event', $invalid, 'alice');
	}

	/**
	 * @return void a grant revoked between the plan and the confirmed call refuses the write
	 */
	public function testGrantRevokedAfterThePlanRefusesTheWrite(): void {
		$this->recurrenceGrants = ['recurrence'];
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO,WE', $this->module->preview('calendar_create_event', self::WEEKLY, 'alice')['recurrence']['rule']);
		$this->recurrenceGrants = [];
		self::assertToolError($this->call('calendar_create_event', self::WEEKLY), ArgumentGrants::message('recurrence', 'calendar.recurrence'));
		$this->assertNoWrites();
	}

	/**
	 * @return void one PUT writes the rule, the excluded date in the event zone, the guest, the organizer and the
	 *              reminder, and the receipt is read back from what the server stored
	 */
	public function testWeeklySeriesKeepsGuestsRemindersAndZone(): void {
		$this->recurrenceGrants = ['recurrence'];
		$item = self::json($this->call('calendar_create_event', self::WEEKLY));
		self::assertCount(1, $this->dav->calls);
		self::assertSame('put', $this->dav->calls[0][0]);
		$event = $this->written();
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO,WE', (string)$event->RRULE);
		self::assertSame('America/Sao_Paulo', (string)$event->EXDATE['TZID']);
		self::assertSame('20260323T090000', $event->EXDATE->getValue());
		self::assertSame('America/Sao_Paulo', (string)$event->DTSTART['TZID']);
		self::assertSame('mailto:bob@example.invalid', (string)$event->ATTENDEE);
		self::assertSame('mailto:alice@example.invalid', (string)$event->ORGANIZER);
		self::assertSame('-PT15M', (string)$event->VALARM->TRIGGER);
		self::assertSame(['rule' => 'FREQ=WEEKLY;COUNT=6;BYDAY=MO,WE', 'dates' => [], 'exceptDates' => ['2026-03-23T12:00:00+00:00'], 'ends' => true], $item['recurrence']);
	}

	/** @return iterable<string, array{bool}> with and without reminders, the two receipt paths of a create */
	public static function receiptPaths(): iterable {
		yield 'without alarms' => [false];
		yield 'with alarms' => [true];
	}

	/**
	 * @param bool $alarms whether the create carries reminders, which reads the stored object back through AlarmReceipt
	 * @return void when the server stores a different repetition than proposed, the receipt reports the stored one
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('receiptPaths')]
	public function testReceiptReportsTheStoredRepetition(bool $alarms): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->dav->rewrite = static fn (string $ics): string => str_replace(
			['RRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO,WE', 'EXDATE;TZID=America/Sao_Paulo:20260323T090000'],
			['RRULE:FREQ=WEEKLY;COUNT=4;BYDAY=MO', "EXDATE;TZID=America/Sao_Paulo:20260330T090000\r\nRDATE;TZID=America/Sao_Paulo:20260410T090000"],
			$ics,
		);
		$arguments = $alarms ? self::WEEKLY : array_diff_key(self::WEEKLY, ['alarms' => true]);
		$item = self::json($this->call('calendar_create_event', $arguments));
		self::assertStringContainsString('COUNT=6', $this->dav->calls[0][1][2], 'the proposal itself is unchanged');
		self::assertSame(['rule' => 'FREQ=WEEKLY;COUNT=4;BYDAY=MO', 'dates' => ['2026-04-10T12:00:00+00:00'], 'exceptDates' => ['2026-03-30T12:00:00+00:00'], 'ends' => true], $item['recurrence']);
	}

	/**
	 * @return void the plan of an endless series lists ten occurrences, says more follow and that it never ends, warns
	 *              that only samples are listed, and renders those lines
	 */
	public function testPlanListsOnlyTheFirstOccurrences(): void {
		$this->recurrenceGrants = ['recurrence'];
		$arguments = ['recurrence' => ['frequency' => 'DAILY']] + self::WEEKLY;
		$plan = $this->module->preview('calendar_create_event', $arguments, 'alice');
		self::assertSame('2026-03-16T12:00:00+00:00', $plan['recurrence']['first'][0]);
		self::assertSame('2026-03-25T12:00:00+00:00', $plan['recurrence']['first'][9]);
		self::assertCount(10, $plan['recurrence']['first']);
		self::assertTrue($plan['recurrence']['more']);
		self::assertFalse($plan['recurrence']['ends']);
		self::assertContains('recurrence_samples', array_column($plan['warnings'], 'type'));
		self::assertNotContains('recurrence_utc', array_column($plan['warnings'], 'type'));
		Translator::use(new JsonL10n('en'));
		$text = (string)(new CalendarPlanRenderer('en'))->renderPlan('calendar_create_event', $plan);
		self::assertStringContainsString('- Repeats: FREQ=DAILY', $text);
		self::assertStringContainsString('- First occurrences: 2026-03-16T12:00:00+00:00, ', $text);
		self::assertStringContainsString('- Ends: never', $text);
		$this->assertNoWrites();
	}

	/**
	 * @return void extra dates are one RDATE in the event zone, with no RRULE
	 */
	public function testExtraDatesAreOneRdateInTheEventZone(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->call('calendar_create_event', ['recurrence' => ['dates' => ['2026-03-20T09:00:00-03:00', '2026-03-27T09:00:00-03:00']]] + self::WEEKLY);
		$event = $this->written();
		self::assertFalse(isset($event->RRULE));
		self::assertCount(1, $event->select('RDATE'));
		self::assertSame('America/Sao_Paulo', (string)$event->RDATE['TZID']);
		self::assertSame(['20260320T090000', '20260327T090000'], $event->RDATE->getParts());
	}

	/**
	 * @return void an all-day series ends on a DATE and its excluded day is a DATE too
	 */
	public function testAllDaySeriesUsesDates(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->call('calendar_create_event', ['calendar' => self::PERSONAL, 'summary' => 'Plantão', 'start' => '2026-03-16', 'end' => '2026-03-17', 'allDay' => true,
			'recurrence' => ['frequency' => 'WEEKLY', 'until' => '2026-04-06', 'exceptDates' => ['2026-03-23']]]);
		$event = $this->written();
		self::assertSame('FREQ=WEEKLY;UNTIL=20260406', (string)$event->RRULE);
		self::assertSame('DATE', (string)$event->EXDATE['VALUE']);
		self::assertSame('20260323', $event->EXDATE->getValue());
	}

	/**
	 * @return void a timed series without timeZone is written in UTC and the plan warns that its local time moves
	 */
	public function testUtcSeriesWarnsAboutDaylightSaving(): void {
		$this->recurrenceGrants = ['recurrence'];
		$plan = $this->module->preview('calendar_create_event', array_diff_key(self::WEEKLY, ['timeZone' => true]), 'alice');
		self::assertTrue($plan['recurrence']['storedInUtc']);
		self::assertContains(RecurrenceMessages::utcSeries(), array_column($plan['warnings'], 'message'));
	}

	/**
	 * @return void an excluded date that is no occurrence, and a series whose only occurrence is excluded, are refused
	 *              before any write (DTSTART always counts as the first occurrence, so an unreachable rule alone is not empty)
	 */
	public function testSeriesThatSabreCannotConfirmIsRefused(): void {
		$this->recurrenceGrants = ['recurrence'];
		foreach ([
			['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3, 'exceptDates' => ['2026-03-17T09:00:00-03:00']],
			['frequency' => 'DAILY', 'count' => 1, 'exceptDates' => ['2026-03-16T09:00:00-03:00']],
		] as $recurrence) {
			try {
				$this->call('calendar_create_event', ['recurrence' => $recurrence] + self::WEEKLY);
				self::fail('A series Sabre cannot confirm was accepted');
			} catch (CalendarArgumentException $refusal) {
				self::assertContains($refusal->getMessage(), [RecurrenceMessages::exceptDateMissed(), RecurrenceMessages::noOccurrence()]);
			}
		}
		$this->assertNoWrites();
	}

	/**
	 * @return VEvent the VEVENT of the only object written
	 */
	private function written(): VEvent {
		$event = Reader::read($this->dav->calls[0][1][2])->VEVENT;
		self::assertInstanceOf(VEvent::class, $event);
		return $event;
	}
}
