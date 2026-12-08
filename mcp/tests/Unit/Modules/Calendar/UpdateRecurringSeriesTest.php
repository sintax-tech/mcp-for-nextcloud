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
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarPlanRenderer;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * calendar_update_event on a whole series: without calendar.recurrence the published limits stay exact; with it the
 * organizer changes the dates, repetition and guests of the series, changed occurrences other clients stored stay
 * verbatim, excluded dates are kept unless replaced, and a change that would leave a changed occurrence off the new
 * dates, switch all-day, or rewrite a repetition this app cannot express is refused before anything is written.
 */
final class UpdateRecurringSeriesTest extends CalendarTestCase {
	/** Mondays at 09:00 in São Paulo, six times from 16 March 2026, with a property of another client. */
	private const MASTER = "UID:series\nDTSTAMP:20260301T120000Z\nSEQUENCE:0\nDTSTART;TZID=America/Sao_Paulo:20260316T090000\nDTEND;TZID=America/Sao_Paulo:20260316T100000\nSUMMARY:Treino\nRRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO\nX-OTHER-CLIENT:kept";
	/** The occurrence of 23 March moved to 11:00 by another client. */
	private const OVERRIDE = "BEGIN:VEVENT\nUID:series\nDTSTAMP:20260301T120000Z\nRECURRENCE-ID;TZID=America/Sao_Paulo:20260323T090000\nDTSTART;TZID=America/Sao_Paulo:20260323T110000\nDTEND;TZID=America/Sao_Paulo:20260323T120000\nSUMMARY:Treino (moved)\nX-OTHER-CLIENT:override\nEND:VEVENT";

	/**
	 * @return void without the grant, text still changes while dates, guests and repetition keep their published refusals
	 */
	public function testWithoutTheGrantThePublishedLimitsStay(): void {
		$this->store('');
		self::assertToolError($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])), CalendarMessages::recurringTiming());
		self::assertToolError($this->call('calendar_update_event', $this->target(['attendees' => ['bob']])), CalendarMessages::recurringAttendees());
		self::assertToolError($this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3]])), ArgumentGrants::message('recurrence', 'calendar.recurrence'));
		$this->assertNoWrites();
		self::json($this->call('calendar_update_event', $this->target(['summary' => 'Treino de força'])));
		self::assertSame('Treino de força', (string)$this->written()->SUMMARY);
	}

	/**
	 * @return void moving the series keeps its rule and other properties, and the receipt reports the stored repetition
	 */
	public function testMovingTheSeriesKeepsItsRule(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('');
		$item = self::json($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])));
		$master = $this->written();
		self::assertSame('20260316T100000', $master->DTSTART->getValue());
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO', (string)$master->RRULE);
		self::assertSame('kept', (string)$master->{'X-OTHER-CLIENT'});
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO', $item['recurrence']['rule']);
	}

	/**
	 * @return void moving the series would leave the changed occurrence of 23 March off its dates: refused, nothing written
	 */
	public function testMoveThatStrandsAChangedOccurrenceIsRefused(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store(self::OVERRIDE);
		self::assertToolError($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])), RecurrenceMessages::changedOccurrencesOff());
		self::assertToolError($this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 1]])), RecurrenceMessages::changedOccurrencesOff());
		$this->assertNoWrites();
	}

	/**
	 * @return void a new rule that still contains the changed occurrence keeps it byte for byte
	 */
	public function testNewRuleKeepsTheChangedOccurrenceVerbatim(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store(self::OVERRIDE);
		$this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 4]]));
		$events = Reader::read($this->dav->calls[0][1][3])->select('VEVENT');
		self::assertSame('FREQ=WEEKLY;COUNT=4;BYDAY=MO', (string)$events[0]->RRULE);
		self::assertSame(str_replace("\n", "\r\n", self::OVERRIDE) . "\r\n", $events[1]->serialize());
	}

	/**
	 * @return void excluded dates are kept when the new repetition omits them and replaced when it lists them
	 */
	public function testExcludedDatesAreKeptUnlessReplaced(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', "\nEXDATE;TZID=America/Sao_Paulo:20260330T090000");
		$this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 8]]));
		self::assertSame('20260330T090000', $this->written()->EXDATE->getValue());
		$this->dav->calls = [];
		$this->store('', "\nEXDATE;TZID=America/Sao_Paulo:20260330T090000");
		$this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 8, 'exceptDates' => ['2026-04-06T09:00:00-03:00']]]));
		self::assertSame('20260406T090000', $this->written()->EXDATE->getValue());
	}

	/**
	 * @return void through the registry, an empty exceptDates removes every excluded date of the series, the PUT carries
	 *              no EXDATE and the receipt reads none back; on create the list still needs a date
	 */
	public function testEmptyExceptDatesClearsTheExclusions(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', "\nEXDATE;TZID=America/Sao_Paulo:20260330T090000");
		$result = $this->registry->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 6, 'exceptDates' => []], 'confirm' => true]), 'alice');
		self::assertSame([], self::json($result)['recurrence']['exceptDates']);
		self::assertFalse(isset($this->written()->EXDATE));
		$this->expectException(\InvalidArgumentException::class);
		$this->registry->call('calendar_create_event', ['calendar' => self::PERSONAL, 'summary' => 'x', 'start' => '2026-03-16T09:00:00-03:00', 'end' => '2026-03-16T10:00:00-03:00',
			'recurrence' => ['frequency' => 'DAILY', 'exceptDates' => []]], 'alice');
	}

	/**
	 * @return void a start the new rule does not describe is refused like on create
	 */
	public function testRuleTheStartIsNotOnIsRefused(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('');
		$this->expectException(CalendarArgumentException::class);
		$this->call('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['TU']]]));
	}

	/**
	 * @return void the organizer's guest change reaches the master only, and the plan says the changed occurrence keeps its own
	 */
	public function testGuestsChangeOnTheMasterAndThePlanSaysSo(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store(self::OVERRIDE);
		$plan = $this->module->preview('calendar_update_event', $this->target(['attendees' => ['bob']]), 'alice');
		self::assertContains(RecurrenceMessages::changedOccurrenceGuests(1), array_column($plan['warnings'], 'message'));
		$this->call('calendar_update_event', $this->target(['attendees' => ['bob']]));
		$events = Reader::read($this->dav->calls[0][1][3])->select('VEVENT');
		self::assertSame('mailto:bob@example.invalid', (string)$events[0]->ATTENDEE);
		self::assertFalse(isset($events[1]->ATTENDEE));
	}

	/**
	 * @return void an invited series organized by somebody else cannot be changed as a whole
	 */
	public function testOnlyTheOrganizerChangesAnInvitedSeries(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', "\nORGANIZER:mailto:bob@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.invalid");
		self::assertToolError($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])), CalendarMessages::notOrganizer());
		$this->assertNoWrites();
	}

	/**
	 * @return void a series nobody is invited to, organized on paper by somebody else, takes guests from the actor, who
	 *              becomes its organizer; one whose changed occurrence invites somebody stays the organizer's
	 */
	public function testGuestsOfAnUninvitedSeriesFollowTheSeriesAdmission(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', "\nORGANIZER:mailto:bob@example.invalid");
		$this->call('calendar_update_event', $this->target(['attendees' => ['carla']]));
		$master = $this->written();
		self::assertSame('mailto:carla@example.invalid', (string)$master->ATTENDEE);
		self::assertSame('mailto:alice@example.invalid', (string)$master->ORGANIZER);
		$this->dav->calls = [];
		$this->store(str_replace("SUMMARY:Treino (moved)", "SUMMARY:Treino (moved)\nORGANIZER:mailto:bob@example.invalid\nATTENDEE:mailto:dave@example.invalid", self::OVERRIDE), "\nORGANIZER:mailto:bob@example.invalid");
		self::assertToolError($this->call('calendar_update_event', $this->target(['attendees' => ['carla']])), CalendarMessages::notOrganizer());
		$this->assertNoWrites();
	}

	/** @return void Changing the organizer of an uninvited series changes only the organizer line of a stored exception. */
	public function testFirstGuestsMigrateOnlyTheExceptionOrganizerLine(): void {
		$this->recurrenceGrants = ['recurrence'];
		$override = str_replace('X-OTHER-CLIENT:override',
			"ORGANIZER;CN=Bob;X-P=1:mailto:bob@example.invalid\nX-KEEP;A=b:valor\nX-OTHER-CLIENT:override", self::OVERRIDE);
		$this->store($override, "\nORGANIZER:mailto:bob@example.invalid");
		$before = Reader::read($this->store->objects[1]['series.ics']['data'])->select('VEVENT')[1];
		$this->call('calendar_update_event', $this->target(['attendees' => ['carla']]));
		$written = Reader::read($this->store->objects[1]['series.ics']['data']);
		$after = $written->select('VEVENT')[1];

		self::assertSame('mailto:alice@example.invalid', (string)$after->ORGANIZER);
		self::assertSame(str_replace($before->ORGANIZER->serialize(), $written->VEVENT->ORGANIZER->serialize(), $before->serialize()), $after->serialize());
	}

	/** @return void An organizer matching the actor keeps the original serialized property. */
	public function testAddingSeriesGuestsPreservesTheActorsCustomOrganizer(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', "\nORGANIZER;CN=Custom;SCHEDULE-AGENT=SERVER:mailto:ALICE@example.invalid");
		$before = Reader::read($this->store->objects[1]['series.ics']['data'])->VEVENT->ORGANIZER->serialize();
		$this->call('calendar_update_event', $this->target(['attendees' => ['carla'], 'send_invitations' => true]));
		self::assertSame($before, $this->written()->ORGANIZER->serialize());
		self::assertSame('mailto:carla@example.invalid', (string)$this->written()->ATTENDEE);
	}

	/**
	 * @return void a series cannot switch to all-day, and a repetition this app cannot write back keeps its dates
	 */
	public function testAmbiguousChangesAreRefused(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('');
		self::assertToolError($this->call('calendar_update_event', $this->target(['allDay' => true, 'start' => '2026-03-16', 'end' => '2026-03-17'])), RecurrenceMessages::seriesAllDay());
		$this->store('', '', 'RRULE:FREQ=MONTHLY;BYSETPOS=-1;BYDAY=MO');
		self::assertToolError($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])), RecurrenceMessages::unreadableRepetition());
		$this->assertNoWrites();
	}

	/** @return iterable<string, array{string, string}> RRULE line and extra master lines of repetitions this app cannot write back */
	public static function unreadable(): iterable {
		yield 'week starting on Sunday' => ['RRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO;WKST=SU', ''];
		yield 'two rules' => ['RRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO', "\nRRULE:FREQ=MONTHLY;COUNT=2"];
		yield 'rule and extra dates' => ['RRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO', "\nRDATE;TZID=America/Sao_Paulo:20260325T090000"];
		yield 'extra dates as periods' => ['', "\nRDATE;VALUE=PERIOD:20260325T120000Z/PT1H"];
	}

	/**
	 * @param string $rule RRULE line, or '' for none
	 * @param string $masterExtra extra master lines
	 * @return void moving the start of a repetition this app cannot write back unchanged is refused, and nothing is written
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unreadable')]
	public function testRepetitionThatCannotBeWrittenBackKeepsItsDates(string $rule, string $masterExtra): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', $masterExtra, $rule);
		self::assertToolError($this->call('calendar_update_event', $this->target(['start' => '2026-03-16T10:00:00-03:00', 'end' => '2026-03-16T11:00:00-03:00'])), RecurrenceMessages::unreadableRepetition());
		$this->assertNoWrites();
	}

	/**
	 * @return void the plan shows the new repetition, the one before it and the changed occurrences kept
	 */
	public function testPlanShowsTheRepetitionBeforeAndTheOccurrencesKept(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store(self::OVERRIDE);
		$plan = $this->module->preview('calendar_update_event', $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 4]]), 'alice');
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO', $plan['recurrence']['previous']['rule']);
		self::assertSame(1, $plan['recurrence']['changedOccurrences']);
		Translator::use(new JsonL10n('en'));
		$text = (string)(new CalendarPlanRenderer('en'))->renderPlan('calendar_update_event', $plan);
		self::assertStringContainsString('- Repeats: FREQ=WEEKLY;COUNT=4;BYDAY=MO', $text);
		self::assertStringContainsString('- Repetition before the change: FREQ=WEEKLY;COUNT=6;BYDAY=MO', $text);
		self::assertStringContainsString('- Changed occurrences kept: 1', $text);
		$this->assertNoWrites();
	}

	/**
	 * @return void a single event given a repetition becomes a series, and a grant revoked after the plan refuses it
	 */
	public function testSingleEventBecomesASeriesOnlyWhileGranted(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store('', '', '');
		$arguments = $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3]]);
		self::assertSame('FREQ=WEEKLY;COUNT=3;BYDAY=MO', $this->module->preview('calendar_update_event', $arguments, 'alice')['recurrence']['rule']);
		$this->recurrenceGrants = [];
		self::assertToolError($this->call('calendar_update_event', $arguments), ArgumentGrants::message('recurrence', 'calendar.recurrence'));
		$this->assertNoWrites();
		$this->recurrenceGrants = ['recurrence'];
		$this->call('calendar_update_event', $arguments);
		self::assertSame('FREQ=WEEKLY;COUNT=3;BYDAY=MO', (string)$this->written()->RRULE);
	}

	/** @return iterable<string, array{string, string}> extra master lines and extra VEVENT of an imported yearly series */
	public static function importedYearly(): iterable {
		yield 'plain' => ['', ''];
		yield 'with an excluded date' => ["\nEXDATE;TZID=America/Sao_Paulo:20260303T090000", ''];
		yield 'with a changed occurrence' => ['', "BEGIN:VEVENT\nUID:yearly\nDTSTAMP:20260101T120000Z\nRECURRENCE-ID;TZID=America/Sao_Paulo:20270103T090000\nDTSTART;TZID=America/Sao_Paulo:20270103T150000\nDTEND;TZID=America/Sao_Paulo:20270103T160000\nSUMMARY:Moved\nEND:VEVENT"];
	}

	/**
	 * @param string $masterExtra extra master lines
	 * @param string $override extra VEVENT
	 * @return void changing only the end of an imported yearly rule by month keeps that rule byte for byte, so Sabre
	 *              expands the same starts as before (its rollover included), with or without exclusions and overrides
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('importedYearly')]
	public function testNewEndKeepsTheStoredRepetition(string $masterExtra, string $override): void {
		$this->recurrenceGrants = ['recurrence'];
		$master = "UID:yearly\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=America/Sao_Paulo:20260131T090000\nDTEND;TZID=America/Sao_Paulo:20260131T100000\nSUMMARY:Yearly\nRRULE:FREQ=YEARLY;COUNT=4;BYMONTH=1,2" . $masterExtra;
		$this->store->addObject(1, 'yearly.ics', self::ics($master, $override));
		$before = $this->starts(Reader::read(self::ics($master, $override)));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'yearly', 'end' => '2026-01-31T10:30:00-03:00']);
		$written = Reader::read($this->dav->calls[0][1][3]);
		self::assertSame('FREQ=YEARLY;COUNT=4;BYMONTH=1,2', (string)$written->VEVENT->RRULE);
		self::assertSame($before, $this->starts($written));
	}

	/**
	 * @return void with the changed occurrence stored before the master, the plan, its warnings and the receipt still
	 *              describe the master, the VEVENT without RECURRENCE-ID
	 */
	public function testMasterIsFoundWhereverItIsStored(): void {
		$this->recurrenceGrants = ['recurrence'];
		$ics = str_replace("\n", "\r\n", "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//test//EN\n" . self::OVERRIDE . "\nBEGIN:VEVENT\n" . self::MASTER . "\nEND:VEVENT\nEND:VCALENDAR\n");
		$this->store->addObject(1, 'series.ics', $ics);
		$arguments = $this->target(['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 4]]);
		$plan = $this->module->preview('calendar_update_event', $arguments, 'alice');
		self::assertSame('FREQ=WEEKLY;COUNT=4;BYDAY=MO', $plan['recurrence']['rule']);
		self::assertSame('FREQ=WEEKLY;COUNT=6;BYDAY=MO', $plan['recurrence']['previous']['rule']);
		self::assertContains('recurrence_warning_scope', array_column($plan['warnings'], 'type'));
		$item = self::json($this->call('calendar_update_event', $arguments));
		self::assertSame('FREQ=WEEKLY;COUNT=4;BYDAY=MO', $item['recurrence']['rule']);
		self::assertSame('Treino', $item['summary']);
	}

	/**
	 * @return void with a changed occurrence (Carla) stored before the master (Bob, replaced by Dave), the scheduling block
	 *              of the receipt reports the master's guests, never the status of the changed occurrence
	 */
	public function testSchedulingReportsTheMasterGuests(): void {
		$this->recurrenceGrants = ['recurrence'];
		$override = str_replace("SUMMARY:Treino (moved)", "SUMMARY:Treino (moved)\nORGANIZER:mailto:alice@example.invalid\nATTENDEE;SCHEDULE-STATUS=1.2:mailto:carla@example.invalid", self::OVERRIDE);
		$master = self::MASTER . "\nORGANIZER:mailto:alice@example.invalid\nATTENDEE;SCHEDULE-STATUS=1.1:mailto:bob@example.invalid";
		$this->store->addObject(1, 'series.ics', str_replace("\n", "\r\n", "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//test//EN\n" . $override . "\nBEGIN:VEVENT\n" . $master . "\nEND:VEVENT\nEND:VCALENDAR\n"));
		$item = self::json($this->call('calendar_update_event', $this->target(['attendees' => ['dave'], 'send_invitations' => true])));
		self::assertSame(['mailto:dave@example.invalid'], array_column($item['scheduling']['participants'], 'email'));
		self::assertNull($item['scheduling']['participants'][0]['scheduleStatus']);
	}

	/**
	 * @return void a series in a Windows time zone keeps its local time across daylight saving time when only its end changes
	 */
	public function testWindowsZoneKeepsTheLocalTime(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store->addObject(1, 'windows.ics', self::ics("UID:windows\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=W. Europe Standard Time:20260316T090000\nDTEND;TZID=W. Europe Standard Time:20260316T100000\nSUMMARY:Call\nRRULE:FREQ=WEEKLY;COUNT=4"));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'windows', 'end' => '2026-03-16T10:30:00+01:00']);
		$written = Reader::read($this->dav->calls[0][1][3]);
		self::assertSame('Europe/Berlin', (string)$written->VEVENT->DTSTART['TZID']);
		self::assertSame('20260316T090000', $written->VEVENT->DTSTART->getValue());
		self::assertSame(['2026-03-16T08:00:00+00:00', '2026-03-23T08:00:00+00:00', '2026-03-30T07:00:00+00:00', '2026-04-06T07:00:00+00:00'], $this->starts($written));
	}

	/**
	 * @return void a new repetition of a series in a Windows zone whose local day differs from its UTC day keeps the local
	 *              day: the yearly rule by month gets BYMONTHDAY=31 (not the UTC 30th), and excluded and extra dates are
	 *              written on their local days; an unresolvable zone refuses the new repetition too
	 */
	public function testWindowsZoneKeepsLocalDaysForANewRepetition(): void {
		$this->recurrenceGrants = ['recurrence'];
		$tokyo = "UID:tokyo\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=Tokyo Standard Time:20260131T003000\nDTEND;TZID=Tokyo Standard Time:20260131T013000\nSUMMARY:Night";
		$this->store->addObject(1, 'tokyo.ics', self::ics($tokyo . "\nRRULE:FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=31"));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'tokyo', 'recurrence' => ['frequency' => 'YEARLY', 'count' => 3, 'byMonth' => [1, 2]]]);
		$written = Reader::read($this->dav->calls[0][1][3]);
		self::assertSame('FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=31', (string)$written->VEVENT->RRULE);
		self::assertSame(['2026-01-30T15:30:00+00:00', '2027-01-30T15:30:00+00:00', '2028-01-30T15:30:00+00:00'], $this->starts($written));
		$this->dav->calls = [];
		$this->store->addObject(1, 'tokyo.ics', self::ics($tokyo . "\nRRULE:FREQ=WEEKLY;COUNT=2"));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'tokyo', 'recurrence' => ['frequency' => 'WEEKLY', 'count' => 3, 'exceptDates' => ['2026-02-07T00:30:00+09:00']]]);
		$event = Reader::read($this->dav->calls[0][1][3])->VEVENT;
		self::assertSame(['Asia/Tokyo', '20260207T003000'], [(string)$event->EXDATE['TZID'], $event->EXDATE->getValue()]);
		$this->dav->calls = [];
		$this->store->addObject(1, 'tokyo.ics', self::ics($tokyo . "\nRRULE:FREQ=WEEKLY;COUNT=2"));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'tokyo', 'recurrence' => ['dates' => ['2026-02-14T00:30:00+09:00']]]);
		$event = Reader::read($this->dav->calls[0][1][3])->VEVENT;
		self::assertSame(['Asia/Tokyo', '20260214T003000'], [(string)$event->RDATE['TZID'], $event->RDATE->getValue()]);
		$this->dav->calls = [];
		$this->store->addObject(1, 'custom.ics', self::ics("UID:custom\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=Custom/Unknown:20260316T090000\nDTEND;TZID=Custom/Unknown:20260316T100000\nSUMMARY:Call"));
		self::assertToolError($this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'custom', 'recurrence' => ['frequency' => 'DAILY', 'count' => 2]]), RecurrenceMessages::seriesZoneUnknown('Custom/Unknown'));
		$this->assertNoWrites();
	}

	/** @return iterable<string, array{string}> TZID of a start whose local day (31st) differs from its UTC day (30th) */
	public static function zonesMovedToUtc(): iterable {
		yield 'Windows alias' => ['Tokyo Standard Time'];
		yield 'IANA name' => ['Asia/Tokyo'];
	}

	/**
	 * @param string $tzid zone of the stored start
	 * @return void a series moved to UTC derives its new repetition from the new start in UTC: BYMONTHDAY=30, the UTC day,
	 *              never the 31st of the zone it had before
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('zonesMovedToUtc')]
	public function testSeriesMovedToUtcDerivesItsRepetitionInUtc(string $tzid): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store->addObject(1, 'tokyo.ics', self::ics("UID:tokyo\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=$tzid:20260131T003000\nDTEND;TZID=$tzid:20260131T013000\nSUMMARY:Night\nRRULE:FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=31"));
		$this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'tokyo', 'timeZone' => 'UTC', 'recurrence' => ['frequency' => 'YEARLY', 'count' => 3, 'byMonth' => [1, 2]]]);
		$written = Reader::read($this->dav->calls[0][1][3]);
		self::assertSame('20260130T153000Z', $written->VEVENT->DTSTART->getValue());
		self::assertSame('FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=30', (string)$written->VEVENT->RRULE);
		self::assertSame(['2026-01-30T15:30:00+00:00', '2027-01-30T15:30:00+00:00', '2028-01-30T15:30:00+00:00'], $this->starts($written));
	}

	/**
	 * @return void a zone Sabre cannot resolve refuses a date change before any write, while a text change still works
	 */
	public function testUnknownZoneRefusesADateChange(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store->addObject(1, 'custom.ics', self::ics("UID:custom\nDTSTAMP:20260101T120000Z\nDTSTART;TZID=Custom/Unknown:20260316T090000\nDTEND;TZID=Custom/Unknown:20260316T100000\nSUMMARY:Call\nRRULE:FREQ=WEEKLY;COUNT=4"));
		self::assertToolError($this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'custom', 'end' => '2026-03-16T10:30:00Z']), RecurrenceMessages::seriesZoneUnknown('Custom/Unknown'));
		$this->assertNoWrites();
		self::json($this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'custom', 'summary' => 'Renamed']));
		self::assertSame('Custom/Unknown', (string)Reader::read($this->dav->calls[0][1][3])->VEVENT->DTSTART['TZID']);
	}

	/**
	 * @param \Sabre\VObject\Component\VCalendar $calendar series object
	 * @return list<string> occurrence starts in UTC as the listing expands them
	 */
	private function starts(\Sabre\VObject\Component\VCalendar $calendar): array {
		$occurrences = (new \OCA\Mcp\Modules\Calendar\Locating\EventExpander())->occurrences($calendar, new \DateTimeImmutable('2026-01-01T00:00:00Z'), new \DateTimeImmutable('2030-01-01T00:00:00Z'));
		return array_map(static fn (array $o): string => $o['start']->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM), $occurrences);
	}

	/**
	 * @param string $override extra VEVENT stored after the master, or ''
	 * @param string $masterExtra extra master lines, each led by a newline
	 * @param string|null $rule RRULE line replacing the default, '' for none
	 * @return void the series is stored in the personal calendar as series.ics, replacing any earlier copy
	 */
	private function store(string $override, string $masterExtra = '', ?string $rule = null): void {
		$master = $rule === null ? self::MASTER : str_replace("\nRRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO", $rule === '' ? '' : "\n" . $rule, self::MASTER);
		$this->store->addObject(1, 'series.ics', self::ics($master . $masterExtra, $override));
	}

	/**
	 * @param array<string, mixed> $arguments update arguments
	 * @return array<string, mixed> the arguments addressed to the stored series
	 */
	private function target(array $arguments): array {
		return ['calendar' => self::PERSONAL, 'uid' => 'series'] + $arguments;
	}

	/**
	 * @return VEvent the master of the only update written
	 */
	private function written(): VEvent {
		self::assertSame('update', $this->dav->calls[0][0]);
		$event = Reader::read($this->dav->calls[0][1][3])->VEVENT;
		self::assertInstanceOf(VEvent::class, $event);
		return $event;
	}
}
