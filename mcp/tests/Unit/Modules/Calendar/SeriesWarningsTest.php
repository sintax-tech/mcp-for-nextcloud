<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;

/**
 * The plan of a new series checks collisions and free/busy on each occurrence Sabre expands, with its own time, never
 * on the start of the master alone and never on an excluded occurrence, names the occurrence of each timed warning and
 * says how many occurrences were checked.
 */
final class SeriesWarningsTest extends CalendarTestCase {
	/** Mondays 16, 23 and 30 March 2026 at 09:00 in São Paulo (12:00 UTC) with Carla, the 30th left out. */
	private const SERIES = [
		'calendar' => self::PERSONAL, 'summary' => 'Treino', 'start' => '2026-03-16T09:00:00-03:00', 'end' => '2026-03-16T10:00:00-03:00',
		'timeZone' => 'America/Sao_Paulo', 'attendees' => ['carla'],
		'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3, 'exceptDates' => ['2026-03-30T09:00:00-03:00']],
	];

	/**
	 * @return void a conflict and a busy guest on the second occurrence are reported with its date, the excluded
	 *              occurrence is neither reported nor asked about, and the scope names the two occurrences checked
	 */
	public function testWarningsFollowTheEffectiveOccurrences(): void {
		$this->recurrenceGrants = ['recurrence'];
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nSUMMARY:Dentista\nDTSTART:20260323T123000Z\nDTEND:20260323T133000Z"));
		$this->store->addObject(1, 'cancelled-day.ics', self::ics("UID:cancelled-day\nSUMMARY:Feriado\nDTSTART:20260330T120000Z\nDTEND:20260330T130000Z"));
		$this->busyBlocks = ['carla@example.invalid' => [['2026-03-23T12:00:00Z', '2026-03-23T13:00:00Z']]];
		$plan = $this->module->preview('calendar_create_event', self::SERIES, 'alice');
		$byType = [];
		foreach ($plan['warnings'] as $warning) {
			$byType[$warning['type']][] = $warning['message'];
		}
		$prefix = RecurrenceMessages::onOccurrence('2026-03-23 09:00', '');
		self::assertCount(1, $byType['collision']);
		self::assertStringStartsWith($prefix, $byType['collision'][0]);
		self::assertStringContainsString('Dentista', $byType['collision'][0]);
		self::assertCount(1, $byType['busy']);
		self::assertStringStartsWith($prefix, $byType['busy'][0]);
		self::assertStringNotContainsString('Feriado', implode("\n", array_column($plan['warnings'], 'message')));
		self::assertSame([RecurrenceMessages::warningScope(2, false)], $byType['recurrence_warning_scope']);
		self::assertSame([['2026-03-16T12:00:00Z', '2026-03-16T13:00:00Z'], ['2026-03-23T12:00:00Z', '2026-03-23T13:00:00Z']], $this->availabilityAsked);
		$this->assertNoWrites();
	}

	/**
	 * @return void an endless series is checked on its first occurrences only, and the plan says so
	 */
	public function testEndlessSeriesDeclaresItsScope(): void {
		$this->recurrenceGrants = ['recurrence'];
		$plan = $this->module->preview('calendar_create_event', ['recurrence' => ['frequency' => 'DAILY']] + self::SERIES, 'alice');
		self::assertContains(RecurrenceMessages::warningScope(10, true), array_column($plan['warnings'], 'message'));
		self::assertCount(10, $this->availabilityAsked);
	}

	/**
	 * @return void a single event keeps exactly the warnings it had, without a scope
	 */
	public function testSingleEventWarningsAreUnchanged(): void {
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nSUMMARY:Dentista\nDTSTART:20260316T123000Z\nDTEND:20260316T133000Z"));
		$plan = $this->module->preview('calendar_create_event', array_diff_key(self::SERIES, ['recurrence' => true]), 'alice');
		$types = array_column($plan['warnings'], 'type');
		self::assertContains('collision', $types);
		self::assertNotContains('recurrence_warning_scope', $types);
		foreach ($plan['warnings'] as $warning) {
			self::assertStringNotContainsString(RecurrenceMessages::onOccurrence('', ''), $warning['message']);
		}
	}
}
