<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Cancellation admits only the selected original native RID and its series, before any preview or effect. */
final class CancelOccurrenceExclusionsTest extends CancellationCase {
	/** @return iterable<string,array{string}> Native DATE, UTC and TZID selectors remain distinct and typed. */
	public static function types(): iterable {
		yield 'DATE' => ['date']; yield 'UTC' => ['utc']; yield 'TZID crossing DST' => ['tzid'];
	}

	/** @param string $type Native master identity type. @return void Another protected RID cannot block this single cancellation. */
	#[DataProvider('types')]
	public function testAnotherProtectedRidAllowsPreviewAndOneConditionalEffect(string $type): void {
		[$selector, $target, $other] = $this->nativeSeries($type);
		$this->protect($other);
		$before = $this->store->objects[1]['occurrences.ics'];
		$plan = $this->cancelPlan($this->arguments(['recurrenceId' => $selector]));
		self::assertTrue($plan['requiresConfirmation']);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
		$item = self::json($this->cancelEffect($this->arguments(['recurrenceId' => $selector])));
		self::assertSame('applied', $item['cancellationReceipt']['status']);
		self::assertTrue($item['cancellationReceipt']['otherComponentsUnchanged']);
		self::assertCount(1, $this->dav->calls);
		self::assertSame('update', $this->dav->calls[0][0]);
		self::assertSame($before['etag'], $this->dav->calls[0][1][2]);
		self::assertNotSame($target->key(), $other->key());
	}

	/** @param string $type Native master identity type. @return void The selected RID refuses both phases before capacity checks or writes. */
	#[DataProvider('types')]
	public function testSelectedProtectedRidRefusesPreviewAndEffect(string $type): void {
		[$selector, $target] = $this->nativeSeries($type);
		$this->protect($target);
		$this->assertDenied($selector);
	}

	/** @return void Series protection still prevents every occurrence and cannot be bypassed by a selected RID. */
	public function testProtectedSeriesRefusesTheSelectedOccurrence(): void {
		$this->protect(null);
		$this->assertDenied(self::RID);
	}

	/** @return void Confirmation obtains fresh complete policy rather than retaining the successful preview snapshot. */
	public function testProtectionAddedAfterPreviewPreventsTheEffect(): void {
		$this->cancelPlan($this->arguments());
		$this->protect(OccurrenceRecurrenceId::instant(new DateTimeImmutable(self::RID)));
		$before = $this->store->objects[1]['occurrences.ics'];
		try { $this->cancelEffect($this->arguments()); self::fail('A preview must not lease occurrence access'); }
		catch (CalendarException $error) { self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage()); }
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A moved override is protected by its original RECURRENCE-ID, never its current DTSTART. */
	public function testMovedOverrideUsesItsOriginalRid(): void {
		$this->protect(OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-03-23T08:00:00Z')));
		$this->assertDenied('2026-03-23T09:00:00+01:00');
	}

	/** @param string $selector Exact native selector. @return void Generic denial leaves native bytes intact and dispatches nothing. */
	private function assertDenied(string $selector): void {
		$before = $this->store->objects[1]['occurrences.ics'];
		$this->cancelCapacity->expects(self::never())->method('assertWritable');
		foreach ([true, false] as $preview) {
			try {
				if ($preview) $this->cancelPlan($this->arguments(['recurrenceId' => $selector]));
				else $this->cancelEffect($this->arguments(['recurrenceId' => $selector]));
				self::fail('Protected occurrence exposed a proposal or effect');
			} catch (CalendarException $error) {
				self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage());
				self::assertNull($error->getPrevious());
			}
		}
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @param OccurrenceRecurrenceId|null $rid Null protects the series, otherwise only this original RID. @return void Real closed codec over the existing fixture config. */
	private function protect(?OccurrenceRecurrenceId $rid): void {
		$base = EventExclusionIdentity::personal('alice', 'occurrences');
		$identity = $rid === null ? $base : new OccurrenceExclusionIdentity($base, $rid);
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
	}

	/** @param string $type Native master type. @return array{string,OccurrenceRecurrenceId,OccurrenceRecurrenceId} Target and another RID in a finite native series. */
	private function nativeSeries(string $type): array {
		if ($type === 'tzid') return ['2026-03-30T09:00:00+02:00', OccurrenceRecurrenceId::instant(new DateTimeImmutable(self::RID)), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-03-23T08:00:00Z'))];
		$date = $type === 'date';
		$start = $date ? 'DTSTART;VALUE=DATE:20260316' : 'DTSTART:20260316T090000Z';
		$end = $date ? 'DTEND;VALUE=DATE:20260317' : 'DTEND:20260316T100000Z';
		$this->store->addObject(1, 'occurrences.ics', self::ics("UID:occurrences\nDTSTAMP:20260301T000000Z\n$start\n$end\nRRULE:FREQ=WEEKLY;COUNT=4\nSUMMARY:Master"));
		return $date ? ['2026-03-23', OccurrenceRecurrenceId::date('20260323'), OccurrenceRecurrenceId::date('20260316')]
			: ['2026-03-23T09:00:00Z', OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-03-23T09:00:00Z')), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-03-16T09:00:00Z'))];
	}
}
