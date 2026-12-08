<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceRecurrenceIdReader;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/** Native properties supply RID type and timezone; the reader never invents recurrence instances. */
final class OccurrenceRecurrenceIdReaderTest extends TestCase {
	/** @param string $properties DTSTART and optional RECURRENCE-ID @return VEvent native parsed fixture */
	private function event(string $properties): VEvent {
		return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Occurrence identity//EN\r\nBEGIN:VEVENT\r\nUID:event-uid\r\nDTSTAMP:20270101T000000Z\r\n$properties" . "END:VEVENT\r\nEND:VCALENDAR\r\n")->VEVENT;
	}

	/** @return void an override is identified by original RID even when moved to another date */
	public function testMovedOverrideKeepsOriginalRecurrenceId(): void {
		$event = $this->event("RECURRENCE-ID:20270315T130000Z\r\nDTSTART:20270317T170000Z\r\nDTEND:20270317T180000Z\r\n");
		$before = $event->serialize();
		$reader = new OccurrenceRecurrenceIdReader();
		$original = $this->event("DTSTART:20270315T130000Z\r\n");
		self::assertSame($reader->fromEvent($original, new DateTimeZone('UTC'))->key(), $reader->fromEvent($event, new DateTimeZone('UTC'))->key());
		self::assertSame($before, $event->serialize());
	}

	/** @return void DATE and DATE-TIME remain distinct while TZIDs resolving to the same instant match */
	public function testNativeDateTypeAndEquivalentTzids(): void {
		$reader = new OccurrenceRecurrenceIdReader();
		$utc = $this->event("DTSTART:20270315T130000Z\r\n");
		$local = $this->event("DTSTART;TZID=America/New_York:20270315T090000\r\n");
		$date = $this->event("DTSTART;VALUE=DATE:20270315\r\n");
		self::assertSame($reader->fromEvent($utc, new DateTimeZone('UTC'))->key(), $reader->fromEvent($local, new DateTimeZone('UTC'))->key());
		self::assertNotSame($reader->fromEvent($date, new DateTimeZone('UTC'))->key(), $reader->fromEvent($utc, new DateTimeZone('UTC'))->key());
	}

	/** @return void native parsing errors do not echo RID bytes or attach a content-bearing exception chain */
	public function testInvalidNativeRidDoesNotLeakItsValue(): void {
		$event = $this->event("RECURRENCE-ID:private-invalid-rid\r\nDTSTART:20270315T130000Z\r\n");
		try {
			(new OccurrenceRecurrenceIdReader())->fromEvent($event, new DateTimeZone('UTC'));
			self::fail('Malformed native RID must be refused');
		} catch (\RuntimeException $error) {
			self::assertSame('Occurrence identity unavailable', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}

	/** @return void floating values require the native collection timezone, never the PHP server default */
	public function testFloatingValueUsesExplicitNativeCalendarZone(): void {
		$reader = new OccurrenceRecurrenceIdReader();
		$floating = $this->event("DTSTART:20270315T090000\r\n");
		$utc = $this->event("DTSTART:20270315T130000Z\r\n");
		self::assertSame($reader->fromEvent($utc, new DateTimeZone('UTC'))->key(), $reader->fromEvent($floating, new DateTimeZone('America/New_York'))->key());
	}
}
