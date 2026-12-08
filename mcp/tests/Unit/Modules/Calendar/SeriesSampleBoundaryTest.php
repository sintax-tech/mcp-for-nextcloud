<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The walk that confirms excluded dates stops on its target, before asking Sabre for one more occurrence: Sabre's
 * valid() throws once its counter passes 3500, even after the last occurrence of a finished series. The largest COUNT
 * accepted (3500) can exclude its 3499th and its 3500th occurrence; a date after its end is reported as no
 * occurrence, and only a series that may go on reports the expansion limit.
 */
final class SeriesSampleBoundaryTest extends TestCase {
	/** First occurrence of every series, a daily one in UTC. */
	private const START = '2026-01-01T12:00:00Z';

	/** @return iterable<string, array{int}> occurrence number excluded from DAILY;COUNT=3500 */
	public static function lastOccurrences(): iterable {
		yield 'occurrence 3499' => [3499];
		yield 'occurrence 3500, the last one' => [3500];
	}

	/**
	 * @param int $number occurrence excluded, counted from 1
	 * @return void the largest series confirms the excluded date without reaching Sabre's ceiling
	 */
	#[DataProvider('lastOccurrences')]
	public function testLargestSeriesExcludesItsLastOccurrences(int $number): void {
		$this->verify(['frequency' => 'DAILY', 'count' => RecurrenceInput::MAX_COUNT, 'exceptDates' => [$this->day($number)]]);
		$this->addToAssertionCount(1);
	}

	/**
	 * @return void a date after the end of the largest series is no occurrence, not an expansion limit
	 */
	public function testDateAfterTheLargestSeriesIsNoOccurrence(): void {
		try {
			$this->verify(['frequency' => 'DAILY', 'count' => RecurrenceInput::MAX_COUNT, 'exceptDates' => [$this->day(3501)]]);
			self::fail('A date after the series was accepted');
		} catch (CalendarArgumentException $refusal) {
			self::assertSame(RecurrenceMessages::exceptDateMissed(), $refusal->getMessage());
		}
	}

	/**
	 * @return void a series without end reports the expansion limit when the date lies beyond Sabre's ceiling
	 */
	public function testEndlessSeriesBeyondTheCeilingReportsTheLimit(): void {
		try {
			$this->verify(['frequency' => 'DAILY', 'exceptDates' => [$this->day(3501)]]);
			self::fail('An endless walk beyond the ceiling did not stop');
		} catch (CalendarException $limit) {
			self::assertSame(CalendarMessages::expansionLimit(), $limit->getMessage());
		}
	}

	/**
	 * @param array<string, mixed> $recurrence argument
	 * @return void nothing when Sabre confirms the series
	 * @throws CalendarArgumentException|CalendarException as SeriesSample::verify() does
	 */
	private function verify(array $recurrence): void {
		$start = new DateTimeImmutable(self::START);
		$timing = new EventTiming($start, $start->modify('+1 hour'), false, null);
		$rule = (new RecurrenceInput(new DateInput()))->parse($recurrence, $timing);
		$calendar = (new EventBuilder())->create('rc-boundary', ['summary' => 'Daily'], $timing, $start);
		(new RecurrenceWriter())->apply($calendar->VEVENT, $rule, $timing);
		(new SeriesSample())->verify($calendar, 'rc-boundary', $rule);
	}

	/**
	 * @param int $number occurrence number, counted from 1
	 * @return string its start, as the tool receives it
	 */
	private function day(int $number): string {
		return (new DateTimeImmutable(self::START))->modify('+' . ($number - 1) . ' days')->format('Y-m-d\TH:i:s\Z');
	}
}
