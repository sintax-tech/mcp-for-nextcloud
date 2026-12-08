<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection, PersonalEventSnapshot, PersonalEventSource, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Policy\{PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission;
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Real occurrence admission composes with the existing Calendar policy transaction, receipts and single-use references. */
final class OccurrenceReferenceCompositionTest extends TestCase {
	/** @return iterable<string, array{bool}> Native common and scheduling occurrences retain their distinct administrative scope. */
	public static function scopes(): iterable {
		yield 'common moved override' => [false];
		yield 'scheduling DATE occurrence' => [true];
	}

	/** @return void Native read precedes the mutex; consumption and undo never recreate the admission token. */
	#[DataProvider('scopes')]
	public function testFreshOccurrenceIssuesConsumesAndCannotBeReusedAfterUndo(bool $scheduled): void {
		$f = new EventRuleFixture($this);
		$selection = $this->selection($scheduled);
		$snapshot = $this->snapshot($scheduled);
		$before = $snapshot->calendar->serialize();
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->with('sharee', $selection->event)->willReturnCallback(function () use ($f, $snapshot): PersonalEventSnapshot {
			self::assertFalse($f->policy->database->dbal->isTransactionActive());
			self::assertNull($f->raw());
			self::assertSame([], $f->policy->eventRows());
			return $snapshot;
		});
		$issued = $f->references->issue($f->policy->revision(), 'sharee', $selection, $this->admission($source));
		self::assertSame(['revision', 'reference', 'expiresAt'], array_keys($issued));
		$document = $f->document->decode($f->raw());
		self::assertSame([], $document['rules']);
		self::assertCount(1, $document['admissionRefs']);
		$reference = $document['admissionRefs'][0];
		self::assertSame('sharee', $reference->owner);
		self::assertSame($scheduled ? EventExclusionIdentity::ADMIN_GLOBAL : EventExclusionIdentity::ADMIN_OWNER, $reference->identity->baseIdentity()->kind);
		self::assertSame($scheduled ? null : 'native-owner', $reference->identity->baseIdentity()->subjectId);
		self::assertSame($selection->rid->key(), $reference->identity->rid->key());
		self::assertSame($before, $snapshot->calendar->serialize());

		$consumed = $f->references->consume($issued['revision'], 'root', $issued['reference']);
		self::assertSame(['revision', 'changed', 'receiptId'], array_keys($consumed));
		self::assertTrue($consumed['changed']);
		self::assertNotNull($consumed['receiptId']);
		$document = $f->document->decode($f->raw());
		self::assertSame([], $document['admissionRefs']);
		self::assertCount(1, $document['rules']);
		self::assertSame($reference->identity->key(), $document['rules'][0]->identity->key());
		foreach (['sensitive-uid', 'native-owner', 'sharee', 'Hidden appointment', $selection->rid->key()] as $private) {
			self::assertStringNotContainsString($private, json_encode($consumed, JSON_THROW_ON_ERROR));
		}
		$undone = $f->undo->restore($consumed['receiptId'], $consumed['revision'], 'root', true);
		self::assertSame([], $f->document->decode($f->raw())['rules']);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
		$raw = $f->raw();
		$rows = $f->policy->eventRows();
		try {
			$f->references->consume($undone['revision'], 'root', $issued['reference']);
			self::fail('Consumed reference must stay unavailable after undo');
		} catch (InvalidArgumentException $error) {
			self::assertSame('Event reference unavailable', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
		self::assertSame($raw, $f->raw());
		self::assertSame($rows, $f->policy->eventRows());
		self::assertSame($undone['revision'], $f->policy->revision());
	}

	/** @return iterable<string, array{string}> Distinct native failures must never issue any local policy effect. */
	public static function refusals(): iterable {
		yield 'moved DTSTART instead of original RID' => ['moved'];
		yield 'cancelled native override' => ['cancelled'];
		yield 'DATE instead of native DATE-TIME RID' => ['wrong-rid-type'];
		yield 'series selection instead of occurrence' => ['wrong-family'];
		yield 'revoked native ACL or session' => ['revoked'];
		yield 'indeterminate native source' => ['unavailable'];
	}

	/** @return void A rejected fresh selection leaves config presence, revision and outbox unchanged. */
	#[DataProvider('refusals')]
	public function testNativeRefusalCannotIssueReferenceOrMutatePolicy(string $failure): void {
		$f = new EventRuleFixture($this);
		$revision = $f->policy->revision();
		$selection = $this->selection(false);
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects($failure === 'wrong-family' ? self::never() : self::once())->method('read')->willReturnCallback(function () use ($f, $failure): PersonalEventSnapshot {
			self::assertFalse($f->policy->database->dbal->isTransactionActive());
			if ($failure === 'revoked') throw new InvalidArgumentException('private UID RID owner');
			if ($failure === 'unavailable') throw new PolicyUnavailable('private UID RID owner');
			$snapshot = $this->snapshot(false);
			if ($failure === 'cancelled') {
				$events = $snapshot->calendar->select('VEVENT');
				$events[1]->STATUS = 'CANCELLED';
			}
			return $snapshot;
		});
		if ($failure === 'wrong-family') {
			$selection = $selection->event;
		} elseif ($failure === 'wrong-rid-type') {
			$selection = new PersonalOccurrenceSelection($selection->event, OccurrenceRecurrenceId::date('20270316'));
		} elseif ($failure === 'moved') {
			$selection = new PersonalOccurrenceSelection($selection->event, OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-18T17:00:00Z')));
		}
		try {
			$f->references->issue($revision, 'sharee', $selection, $this->admission($source));
			self::fail('Native refusal must close issuance');
		} catch (InvalidArgumentException|PolicyUnavailable $error) {
			self::assertInstanceOf($failure === 'unavailable' ? PolicyUnavailable::class : InvalidArgumentException::class, $error);
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private', $error->getMessage());
		}
		self::assertNull($f->raw());
		self::assertSame($revision, $f->policy->revision());
		self::assertSame([], $f->policy->eventRows());
	}

	/** @return void An explicitly closed activation barrier prevents even the fresh native admission read. */
	public function testClosedBarrierDoesNotReadOrIssue(): void {
		$f = new EventRuleFixture($this, false);
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('read');
		$revision = $f->policy->revision();
		try {
			$f->references->issue($revision, 'sharee', $this->selection(false), $this->admission($source));
			self::fail('Closed barrier must refuse issuance');
		} catch (ScopeInactive) {
			self::assertNull($f->raw());
			self::assertSame($revision, $f->policy->revision());
			self::assertSame([], $f->policy->eventRows());
		}
	}

	/** @param PersonalEventSource $source Shared fresh native source double. @return CalendarOccurrenceAdmission Real native expansion and admission. */
	private function admission(PersonalEventSource $source): CalendarOccurrenceAdmission {
		return new CalendarOccurrenceAdmission($source, new EventExpander(), new OccurrenceRecurrenceIdReader());
	}

	/** @param bool $scheduled Native scenario kind. @return PersonalOccurrenceSelection Exact selected source and original typed RID. */
	private function selection(bool $scheduled): PersonalOccurrenceSelection {
		$event = new PersonalEventSelection('shared', 'event.ics', 'sensitive-uid', new PersonalEventQuery(
			new DateTimeImmutable('2027-03-14T00:00:00Z'), new DateTimeImmutable('2027-03-19T00:00:00Z'),
		));
		$rid = $scheduled ? OccurrenceRecurrenceId::date('20270316') : OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-16T13:00:00Z'));
		return new PersonalOccurrenceSelection($event, $rid);
	}

	/** @param bool $scheduled Native scheduling DATE or common moved override. @return PersonalEventSnapshot Unexpanded original ICS and native owner. */
	private function snapshot(bool $scheduled): PersonalEventSnapshot {
		$dates = $scheduled ? "DTSTART;VALUE=DATE:20270315\r\nDTEND;VALUE=DATE:20270316\r\nORGANIZER:mailto:hidden@example.invalid\r\n" : "DTSTART:20270315T130000Z\r\nDTEND:20270315T140000Z\r\n";
		$override = $scheduled ? '' : "BEGIN:VEVENT\r\nUID:sensitive-uid\r\nRECURRENCE-ID:20270316T130000Z\r\nDTSTART:20270318T170000Z\r\nDTEND:20270318T180000Z\r\nEND:VEVENT\r\n";
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Occurrence composition//EN\r\nBEGIN:VEVENT\r\nUID:sensitive-uid\r\nDTSTAMP:20270101T000000Z\r\nSUMMARY:Hidden appointment\r\n$dates" . "RRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\n$override" . "END:VCALENDAR\r\n";
		return new PersonalEventSnapshot('native-owner', Reader::read($ics), new DateTimeZone('UTC'));
	}
}
