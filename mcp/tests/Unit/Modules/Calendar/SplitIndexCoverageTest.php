<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Editing\SplitIndexCoverage;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitMessages;
use OCA\Mcp\Modules\Calendar\Writing\IndexedRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each side of a split must stay inside the range the pinned native indexer stores, or time-range searches miss it. */
final class SplitIndexCoverageTest extends TestCase {
	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return iterable<string, array{string, string, bool}> Pin, master lines plus extra components, and whether the native range covers every occurrence. */
	public static function documents(): iterable {
		$weekly = "DTSTART:20260330T070000Z\nDTEND:20260330T080000Z\nRRULE:FREQ=WEEKLY;COUNT=4";
		foreach (['34', '35'] as $major) {
			yield "NC$major plain rule" => [$major, $weekly, true];
			yield "NC$major cancelled override is not an occurrence" => [$major, $weekly . "\nEND:VEVENT\nBEGIN:VEVENT\nUID:fork\nDTSTAMP:20260101T000000Z\n"
				. "RECURRENCE-ID:20260406T070000Z\nDTSTART:20260601T070000Z\nDTEND:20260601T080000Z\nSTATUS:CANCELLED", true];
		}
		// DURATION:P1D is a civil day (RFC 5545): 23 hours when the clocks go forward, 25 when they go back.
		$spring = "DTSTART;TZID=Europe/Berlin:20260327T120000\nDURATION:P1D\nRRULE:FREQ=DAILY;COUNT=2";
		$autumn = "DTSTART;TZID=Europe/Berlin:20261023T120000\nDURATION:P1D\nRRULE:FREQ=DAILY;COUNT=2";
		yield 'NC34 day-long occurrence ending after the clocks go forward' => ['34', $spring, true];
		yield 'NC35 day-long occurrence ending after the clocks go forward' => ['35', $spring, true];
		yield 'NC35 day-long occurrence ending after the clocks go back' => ['35', $autumn, true];
		yield 'NC34 native civil-day range also covers the autumn transition' => ['34', $autumn, true];
		yield 'NC34 explicit dates of a single component are not indexed' => ['34', "DTSTART:20260330T070000Z\nDTEND:20260330T080000Z\nRDATE:20260402T070000Z", false];
		yield 'NC35 indexes explicit dates without a rule' => ['35', "DTSTART:20260330T070000Z\nDTEND:20260330T080000Z\nRDATE:20260402T070000Z", true];
		yield 'NC35 rule end hides a later explicit date' => ['35', $weekly . "\nRDATE:20260601T070000Z", false];
		yield 'NC34 iterator ignores the rule beside an explicit date' => ['34', $weekly . "\nRDATE:20260401T070000Z", false];
		yield 'NC35 start hides an override moved earlier' => ['35', $weekly . "\nEND:VEVENT\nBEGIN:VEVENT\nUID:fork\nDTSTAMP:20260101T000000Z\n"
			. "RECURRENCE-ID:20260406T070000Z\nDTSTART:20260329T070000Z\nDTEND:20260329T080000Z", false];
		yield 'NC34 iterator places an override moved earlier' => ['34', $weekly . "\nEND:VEVENT\nBEGIN:VEVENT\nUID:fork\nDTSTAMP:20260101T000000Z\n"
			. "RECURRENCE-ID:20260406T070000Z\nDTSTART:20260329T070000Z\nDTEND:20260329T080000Z", true];
	}

	/** @param string $major Pin. @param string $lines Master lines and further components. @param bool $covered Whether the split may store it. @return void Refused exactly when the native range leaves an occurrence out. */
	#[DataProvider('documents')]
	public function testNativeRangeMustCoverEveryOccurrence(string $major, string $lines, bool $covered): void {
		$document = SeriesSplitCalendars::read(SeriesSplitCalendars::calendar("UID:fork\nDTSTAMP:20260101T000000Z\nSUMMARY:Side\n" . $lines));
		$coverage = new SplitIndexCoverage(self::pinned($major));
		if (str_contains($lines, 'DURATION:P1D')) {
			// The SHA-checked native method adds DateInterval to the local DateTime; it does not add 86400 seconds.
			self::assertSame((new \OCA\Mcp\Modules\Calendar\Composing\IntendedRange())->of($document), self::pinned($major)->range($document->serialize()));
		}
		if (!$covered) {
			$this->expectException(CalendarException::class);
			$this->expectExceptionMessage(SeriesSplitMessages::unindexable());
		}
		$coverage->assertCovered($document);
		self::assertTrue($covered);
	}

	/** @param string $major Pin. @return IndexedRange The verbatim pinned indexer, without any backend, SQL or write. */
	public static function pinned(string $major): IndexedRange {
		return new class(PinnedRecurrenceIndex::reader($major)) implements IndexedRange {
			/** @param object $reader Pinned getDenormalizedData. */
			public function __construct(private object $reader) {}
			/** {@inheritDoc} */
			public function range(string $calendarData): array {
				$data = $this->reader->getDenormalizedData($calendarData);
				return ['first' => (int)$data['firstOccurence'], 'last' => (int)$data['lastOccurence']];
			}
		};
	}
}
