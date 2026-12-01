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
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\PersonalEventQuery;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSnapshot;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSource;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceRecurrenceIdReader;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Shared native read plus real Sabre expansion; no storage, session impersonation or client owner/organizer claims. */
final class CalendarOccurrenceAdmissionTest extends TestCase {
	/** @return void context keeps the native owner even when scheduling scope is global */
	public function testPreparationKeepsOwnerActorAndOriginalRidFromOneFreshSnapshot(): void {
		$snapshot = $this->snapshot("ORGANIZER:mailto:organizer@example.invalid\r\n");
		$before = $snapshot->calendar->serialize();
		$base = $this->base();
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->with('sharee', $base)->willReturn($snapshot);
		$preparation = new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader());
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-16T13:00:00Z'));
		$context = $preparation->prepare('sharee', new PersonalOccurrenceSelection($base, $rid));
		self::assertSame('occurrence', $preparation->family());
		self::assertSame('sharee', $context->actorId);
		self::assertSame('native-owner', $context->ownerId);
		self::assertSame('exact-uid', $context->uid);
		self::assertTrue($context->scheduled);
		self::assertSame($rid->key(), $context->rid->key());
		self::assertSame((new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('sharee', 'exact-uid'), $rid))->key(), $context->key());
		self::assertSame($before, $snapshot->calendar->serialize());
	}

	/** @return PersonalEventSelection exact object/query pointers supplied to the fresh native reader */
	private function base(): PersonalEventSelection {
		return new PersonalEventSelection('shared-calendar', 'event.ics', 'exact-uid', new PersonalEventQuery(
			new DateTimeImmutable('2027-03-14T00:00:00Z'), new DateTimeImmutable('2027-03-19T00:00:00Z'),
		));
	}

	/** @param string $extra master properties @return PersonalEventSnapshot native source with a moved override */
	private function snapshot(string $extra = ''): PersonalEventSnapshot {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Occurrence admission//EN\r\nBEGIN:VEVENT\r\nUID:exact-uid\r\nDTSTAMP:20270101T000000Z\r\nDTSTART;TZID=America/New_York:20270315T090000\r\nDTEND;TZID=America/New_York:20270315T100000\r\nRRULE:FREQ=DAILY;COUNT=3\r\n$extra" . "END:VEVENT\r\nBEGIN:VEVENT\r\nUID:exact-uid\r\nRECURRENCE-ID;TZID=America/New_York:20270316T090000\r\nDTSTART:20270318T170000Z\r\nDTEND:20270318T180000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		return new PersonalEventSnapshot('native-owner', Reader::read($ics), new DateTimeZone('America/New_York'));
	}

	/** @return void common shared calendar uses its native owner, not the requesting sharee */
	public function testCommonOccurrenceUsesNativeOwnerAndOriginalRid(): void {
		$snapshot = $this->snapshot(); $before = $snapshot->calendar->serialize(); $base = $this->base();
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->with('sharee', $base)->willReturn($snapshot);
		$admission = new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader());
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-16T13:00:00Z'));
		$identity = $admission->admit('sharee', new PersonalOccurrenceSelection($base, $rid));
		self::assertSame('occurrence', $identity->family());
		self::assertSame(EventExclusionIdentity::ADMIN_OWNER, $identity->baseIdentity()->kind);
		self::assertSame('native-owner', $identity->baseIdentity()->subjectId);
		self::assertSame($rid->key(), $identity->rid->key());
		self::assertSame($before, $snapshot->calendar->serialize(), 'Native original ICS, RID and VTIMEZONE are never changed');
	}

	/** @return void native floating DTSTART follows the calendar timezone supplied by the shared source */
	public function testFloatingMasterUsesTheNativeCalendarTimezone(): void {
		$snapshot = $this->snapshot();
		unset($snapshot->calendar->VEVENT->DTSTART['TZID'], $snapshot->calendar->VEVENT->DTEND['TZID']);
		$before = $snapshot->calendar->serialize();
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturn($snapshot);
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T13:00:00Z'));
		$identity = (new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', new PersonalOccurrenceSelection($this->base(), $rid));
		self::assertSame($rid->key(), $identity->rid->key());
		self::assertSame($before, $snapshot->calendar->serialize());
	}

	/** @return void the N5 selection window bounds native expansion even when the UID exists */
	public function testOriginalRidOutsideTheNativeSelectionWindowIsRefused(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturn($this->snapshot());
		$base = new PersonalEventSelection('shared-calendar', 'event.ics', 'exact-uid', new PersonalEventQuery(new DateTimeImmutable('2027-03-19T00:00:00Z'), new DateTimeImmutable('2027-03-20T00:00:00Z')));
		$this->expectException(InvalidArgumentException::class);
		(new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', new PersonalOccurrenceSelection($base, OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T13:00:00Z'))));
	}

	/** @return void master ORGANIZER is preserved even when the moved override omits it */
	public function testScheduledOccurrenceDerivesGlobalScopeFromNativeMaster(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturn($this->snapshot("ORGANIZER:mailto:organizer@example.invalid\r\n"));
		$identity = (new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', new PersonalOccurrenceSelection(
			$this->base(), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-16T13:00:00Z')),
		));
		self::assertSame(EventExclusionIdentity::ADMIN_GLOBAL, $identity->baseIdentity()->kind);
		self::assertNull($identity->baseIdentity()->subjectId);
	}

	/** @return void the moved DTSTART is not a valid identity for the moved occurrence */
	public function testMovedStartAndWrongTypedRidAreNotSelectable(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willReturn($this->snapshot());
		$admission = new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader());
		foreach ([OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-18T17:00:00Z')), OccurrenceRecurrenceId::date('20270316')] as $rid) {
			try {
				$admission->admit('sharee', new PersonalOccurrenceSelection($this->base(), $rid));
				self::fail('A non-original RID must be refused');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Invalid occurrence selection', $error->getMessage());
				self::assertNull($error->getPrevious());
			}
		}
	}

	/** @return void series DTOs are rejected before a native read and never promoted to occurrence */
	public function testWrongGranularityNeverReachesTheNativeSource(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('read');
		$this->expectException(InvalidArgumentException::class);
		(new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', $this->base());
	}

	/** @return void ACL/session revocation at the shared source is rechecked on every attempt, without raw messages */
	public function testRevokedSourceIsUniformlyRefusedWithoutIdentityData(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->willThrowException(new InvalidArgumentException('private UID and RID'));
		try {
			(new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', new PersonalOccurrenceSelection($this->base(), OccurrenceRecurrenceId::date('20270316')));
			self::fail('Unreadable selection must be refused');
		} catch (InvalidArgumentException $error) {
			self::assertSame('Invalid occurrence selection', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}

	/** @return void unavailable native data remains policy failure instead of being mistaken for absence */
	public function testIndeterminateNativeFailureStaysClosedWithoutPreviousException(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('read')->willThrowException(new PolicyUnavailable('private object details'));
		try {
			(new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader()))->admit('sharee', new PersonalOccurrenceSelection($this->base(), OccurrenceRecurrenceId::date('20270316')));
			self::fail('Indeterminate native source must fail closed');
		} catch (PolicyUnavailable $error) {
			self::assertSame('Occurrence admission unavailable', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}
}
