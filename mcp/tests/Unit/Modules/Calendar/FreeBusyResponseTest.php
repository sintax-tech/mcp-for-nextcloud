<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Integration\FreeBusyResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the pinned parser on actual VFREEBUSY data, including partial and invalid native responses. */
final class FreeBusyResponseTest extends TestCase {
	/** @param string $period optional FREEBUSY line @param string $status scheduling status @return string one native response row */
	private function row(string $period, string $status = '2.0;Success'): string {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Test//EN\r\nBEGIN:VFREEBUSY\r\nUID:query\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270601T120000Z\r\nDTEND:20270601T130000Z\r\n" . $period . "END:VFREEBUSY\r\nEND:VCALENDAR\r\n";
		return '<c:response><c:recipient><d:href>mailto:bob@example.invalid</d:href></c:recipient><c:request-status>' . $status
			. '</c:request-status><c:calendar-data>' . htmlspecialchars($ics, ENT_XML1) . '</c:calendar-data></c:response>';
	}

	/** @param string $rows native results @return string standard schedule-response envelope */
	private function xml(string $rows): string {
		return '<c:schedule-response xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:d="DAV:">' . $rows . '</c:schedule-response>';
	}

	/** @return iterable<string,array{string,bool}> native busy kinds and half-open interval boundaries */
	public static function periods(): iterable {
		foreach (['BUSY', 'BUSY-UNAVAILABLE', 'BUSY-TENTATIVE'] as $type) yield $type => ["FREEBUSY;FBTYPE=$type:20270601T120000Z/20270601T130000Z\r\n", false];
		yield 'implicit BUSY' => ["FREEBUSY:20270601T120000Z/PT1H\r\n", false];
		yield 'FREE' => ["FREEBUSY;FBTYPE=FREE:20270601T120000Z/20270601T130000Z\r\n", true];
		yield 'empty' => ['', true];
		yield 'touching end' => ["FREEBUSY:20270601T110000Z/20270601T120000Z\r\n", true];
		yield 'touching start' => ["FREEBUSY:20270601T130000Z/20270601T140000Z\r\n", true];
	}

	/** @param string $period native period @param bool $free native expected verdict @return void */
	#[DataProvider('periods')]
	public function testNativeEvaluatorOwnsBusyKindsAndBoundaries(string $period, bool $free): void {
		$results = (new FreeBusyResponse())->read($this->xml($this->row($period)), new DateTimeImmutable('2027-06-01T12:00:00Z'), new DateTimeImmutable('2027-06-01T13:00:00Z'));
		self::assertCount(1, $results);
		self::assertSame('mailto:bob@example.invalid', $results[0]->getAttendeeEmail());
		self::assertSame($free, $results[0]->isAvailable());
	}

	/** @return void denied/omitted entries cannot become available; valid duplicates remain visible to the conflict reducer */
	public function testPartialAndConflictingResponsesArePreserved(): void {
		$xml = $this->xml($this->row('') . $this->row('', '3.7;Not found') . $this->row("FREEBUSY:20270601T120000Z/20270601T130000Z\r\n"));
		$results = (new FreeBusyResponse())->read($xml, new DateTimeImmutable('2027-06-01T12:00:00Z'), new DateTimeImmutable('2027-06-01T13:00:00Z'));
		self::assertCount(2, $results);
		self::assertTrue($results[0]->isAvailable());
		self::assertFalse($results[1]->isAvailable());
	}

	/** @return void Detailed native periods are limited to the requesting account and clipped to the checked interval. */
	public function testOnlyActorBusyPeriodsAreKept(): void {
		$windowStart = new DateTimeImmutable('next Monday 12:00 UTC');
		$windowEnd = $windowStart->modify('+1 hour');
		$ical = static fn (DateTimeImmutable $time): string => $time->format('Ymd\THis\Z');
		$range = "FREEBUSY;FBTYPE=BUSY-TENTATIVE:" . $ical($windowStart->modify('-15 minutes')) . "/PT30M,"
			. $ical($windowStart->modify('+15 minutes')) . "/PT15M\r\n";
		$range .= "FREEBUSY;FBTYPE=FREE:" . $ical($windowStart) . "/PT1H\r\n";
		$actor = strtr($this->row($range), [
			'bob@example.invalid' => 'alice@example.invalid', '20270601T120000Z' => $ical($windowStart), '20270601T130000Z' => $ical($windowEnd),
		]);
		$results = (new FreeBusyResponse())->read($this->xml($actor . $this->row($range)), $windowStart, $windowEnd, 'ALICE@example.invalid');
		self::assertCount(2, $results);
		self::assertSame([[$windowStart->getTimestamp(), $windowStart->modify('+30 minutes')->getTimestamp()]], $results[0]->busyPeriods);
		self::assertNull($results[1]->busyPeriods);
		self::assertFalse($results[1]->isAvailable());
	}

	/** @return void A successful response is usable as personal comparison evidence only when it covers the request. */
	public function testIncompleteCoveragePreservesTheNativeVerdictWithoutPersonalEvidence(): void {
		$end = new DateTimeImmutable('next Monday 13:00 UTC');
		$row = strtr($this->row(''), [
			'20270601T120000Z' => $end->modify('-1 hour')->format('Ymd\THis\Z'), '20270601T130000Z' => $end->format('Ymd\THis\Z'),
		]);
		$result = (new FreeBusyResponse())->read($this->xml($row), $end->modify('-90 minutes'), $end, 'bob@example.invalid')[0];
		self::assertTrue($result->isAvailable());
		self::assertNull($result->busyPeriods);
	}

	/** @return iterable<string,array{string}> successful but malformed data must fail closed */
	public static function invalid(): iterable {
		yield 'non XML' => ['broken'];
		yield 'wrong root' => ['<wrong/>'];
		yield 'success without data' => ['<c:schedule-response xmlns:c="urn:ietf:params:xml:ns:caldav"><c:response><c:request-status>2.0;Success</c:request-status></c:response></c:schedule-response>'];
	}

	/** @param string $xml malformed response @return void */
	#[DataProvider('invalid')]
	public function testMalformedResponsesNeverBecomeFree(string $xml): void {
		$this->expectException(\Throwable::class);
		(new FreeBusyResponse())->read($xml, new DateTimeImmutable('2027-06-01T12:00:00Z'), new DateTimeImmutable('2027-06-01T13:00:00Z'));
	}
}
