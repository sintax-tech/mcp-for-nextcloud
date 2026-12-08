<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Cancellation plans are inert; confirmed calls revalidate and use one update, with measured partial/uncertain receipts. */
final class CancelOccurrenceFlowTest extends CancellationCase {
	/** @return void Before/after and cancellation scope describe the original instance without scheduling or changing storage. */
	public function testPreviewKeepsTheObjectAndNamesOnlyOneOriginalOccurrence(): void {
		$before = $this->store->objects[1]['occurrences.ics'];
		$plan = $this->cancelPlan($this->arguments());
		self::assertTrue($plan['requiresConfirmation']);
		self::assertSame(self::RID, $plan['recurrenceId']);
		self::assertSame('occurrence', $plan['cancellation']['scope']);
		self::assertSame('exdate', $plan['cancellation']['representation']);
		self::assertTrue($plan['cancellation']['seriesObjectPreserved']);
		self::assertFalse($plan['recoverable']);
		self::assertStringContainsString('does not use the calendar trash', $plan['consequence']);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void No new object and no deletion: the original URI/UID and ETag identify a single conditional update. */
	public function testEffectUsesOneIfMatchUpdateAndReadsTheCancellationBack(): void {
		$before = $this->store->objects[1]['occurrences.ics'];
		$item = self::json($this->cancelEffect($this->arguments()));
		self::assertSame('occurrences', $item['uid']);
		self::assertSame(self::RID, $item['recurrenceId']);
		self::assertTrue($item['cancelled']);
		self::assertSame('applied', $item['cancellationReceipt']['status']);
		self::assertTrue($item['cancellationReceipt']['objectPreserved']);
		self::assertTrue($item['cancellationReceipt']['otherComponentsUnchanged']);
		self::assertCount(1, $this->dav->calls);
		self::assertSame('update', $this->dav->calls[0][0]);
		self::assertSame($before['etag'], $this->dav->calls[0][1][2]);
		self::assertArrayHasKey('occurrences.ics', $this->store->objects[1]);
	}

	/** @return void An original EXDATE proves a no-op only after the nominal occurrence and policy are admitted. */
	public function testAlreadyExcludedOccurrenceHasNoWriteOrInvitation(): void {
		$args = $this->arguments(['recurrenceId' => '2026-04-06T07:00:00Z', 'send_invitations' => true]);
		$before = $this->store->objects[1]['occurrences.ics'];
		$item = self::json($this->cancelEffect($args));
		self::assertTrue($item['alreadyCancelled']);
		self::assertFalse($item['scheduling']['attempted']);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return iterable<string, array{string}> Every cancellation grant remains independently revocable. */
	public static function grants(): iterable {
		foreach (['delete', 'recurrence', 'occurrence.delete'] as $operation) { yield $operation => [$operation]; }
	}

	/** @param string $operation Revoked grant. @return void Policy precedes argument validation in preview and effect. */
	#[DataProvider('grants')]
	public function testMissingGrantRefusesBeforeParsingAndDispatch(string $operation): void {
		$this->recurrenceGrants = array_values(array_diff($this->recurrenceGrants, [$operation]));
		foreach ([true, false] as $preview) {
			try {
				if ($preview) { $this->cancelPlan($this->arguments(['recurrenceId' => 'invalid'])); }
				else { $this->cancelEffect($this->arguments(['recurrenceId' => 'invalid'])); }
				self::fail('Missing cancellation authority was allowed');
			} catch (CalendarException $error) {
				self::assertStringContainsString('calendar.' . $operation, $error->getMessage());
				self::assertStringNotContainsString('Invalid ISO date', $error->getMessage());
			}
		}
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A guest cannot turn an attendee answer into a cancellation, even with a writable owned calendar. */
	public function testCalendarOwnerWhoIsOnlyAnAttendeeCannotCancel(): void {
		$this->seed("ORGANIZER:mailto:bob@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.invalid\n");
		foreach ([true, false] as $preview) {
			try {
				if ($preview) { $this->cancelPlan($this->arguments()); } else { $this->cancelEffect($this->arguments()); }
				self::fail('A non-organizer cancelled an invitation');
			} catch (CalendarException $error) { self::assertStringContainsString('organizer', strtolower($error->getMessage())); }
		}
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A successful preview is no permission lease: revalidate both grant and native capacity before the effect. */
	public function testRevocationAfterPreviewPreventsTheEffect(): void {
		$this->cancelPlan($this->arguments());
		$this->recurrenceGrants = ['delete', 'recurrence'];
		$this->expectException(CalendarException::class);
		try { $this->cancelEffect($this->arguments()); } finally { self::assertSame([], $this->dav->calls); }
	}

	/** @return void Native admission is read again at confirmation; the proposal never leaks into storage on failure. */
	public function testNativeCapacityIsRevalidatedAtTheEffect(): void {
		$available = true;
		$this->cancelCapacity->expects(self::exactly(2))->method('assertWritable')->willReturnCallback(static function () use (&$available): void {
			if (!$available) { throw CalendarException::blocked(RecurrenceCapacityTest::UNAVAILABLE); }
		});
		$before = $this->store->objects[1]['occurrences.ics'];
		$this->cancelPlan($this->arguments()); $available = false;
		$this->expectExceptionMessage(RecurrenceCapacityTest::UNAVAILABLE);
		try { $this->cancelEffect($this->arguments()); }
		finally { self::assertSame($before, $this->store->objects[1]['occurrences.ics']); self::assertSame([], $this->dav->calls); }
	}

	/** @return void A stale client ETag is a definite pre-write refusal, never a retry of a different resource. */
	public function testStaleEtagDoesNotDispatch(): void {
		$this->expectException(CalendarException::class);
		try { $this->cancelEffect($this->arguments(['etag' => '"stale"'])); }
		finally { self::assertSame([], $this->dav->calls); }
	}

	/** @return void Readback disagreement is partial and does not silently claim preservation or repeat the write. */
	public function testReadbackDisagreementIsPartial(): void {
		$this->dav->schedule = static function (string $ics): string {
			$calendar = \Sabre\VObject\Reader::read($ics); $calendar->VEVENT->SUMMARY = 'Changed by native plugin'; return $calendar->serialize();
		};
		$result = $this->cancelEffect($this->arguments(['send_invitations' => true]));
		$item = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('partial', $item['cancellationReceipt']['status']);
		self::assertFalse($item['cancellationReceipt']['otherComponentsUnchanged']);
		self::assertTrue($result['isError']);
		self::assertCount(1, $this->dav->calls);
	}

	/** @return void An ambiguous write failure exposes no native error content and never triggers a second attempt. */
	public function testAmbiguousWriteFailureIsUncertain(): void {
		$this->dav->failureFor['update'] = new \RuntimeException('private native detail');
		$result = $this->cancelEffect($this->arguments()); $item = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('uncertain', $item['cancellationReceipt']['status']);
		self::assertNull($item['cancelled']);
		self::assertTrue($result['isError']);
		self::assertStringNotContainsString('private native detail', json_encode($result, JSON_THROW_ON_ERROR));
		self::assertCount(1, $this->dav->calls);
	}
	/** @return void Cancellation does not depend on trash retention; whole-object deletion keeps its separate policy. */
	public function testCancellationDoesNotRequireCalendarTrash(): void {
		$this->retention = '0';
		$item = self::json($this->cancelEffect($this->arguments()));
		self::assertSame('applied', $item['cancellationReceipt']['status']);
		self::assertSame('update', $this->dav->calls[0][0]);
	}

	/** @return void Preview may show a shared calendar, but the effect still needs explicit shared acknowledgment. */
	public function testSharedCalendarNeedsConfirmationAgainAtTheEffect(): void {
		$this->store->addObject(3, 'occurrences.ics', $this->store->objects[1]['occurrences.ics']['data']);
		$args = $this->arguments(['calendar' => self::TEAM]);
		$plan = $this->cancelPlan($args);
		self::assertNotEmpty($plan['shared']);
		$this->expectException(CalendarException::class);
		try { $this->cancelEffect($args); } finally { self::assertSame([], $this->dav->calls); }
	}

	/** @return void Full-object classification protects even a public-looking selected override in another owner's private series. */
	public function testPrivateSharedSeriesDoesNotExposeAnInstancePlan(): void {
		$calendar = $this->stored(); $this->master($calendar)->CLASS = 'PRIVATE';
		$this->store->addObject(3, 'occurrences.ics', $calendar->serialize());
		try {
			$this->cancelPlan($this->arguments(['calendar' => self::TEAM]));
			self::fail('A private series exposed a cancellation preview');
		} catch (CalendarException $error) {
			self::assertStringNotContainsString('Master', $error->getMessage());
			self::assertStringNotContainsString('External moved occurrence', $error->getMessage());
		}
		self::assertSame([], $this->dav->calls);
	}

	/** @return iterable<string, array{bool}> Scope exclusion and an unreadable scope are distinct fail-closed states. */
	public static function scopes(): iterable { yield 'excluded' => [false]; yield 'unavailable' => [true]; }

	/** @param bool $unavailable Native scope storage is unavailable instead of empty. @return void Scope admission precedes a malformed selector, with no effect or event projection. */
	#[DataProvider('scopes')]
	public function testScopeCannotBeBypassedByCancellation(bool $unavailable): void {
		if ($unavailable) { $this->scope->unavailable = true; } else { $this->scope->restrict('calendar', []); }
		$this->expectException(\RuntimeException::class);
		try { $this->cancelPlan($this->arguments(['recurrenceId' => 'invalid'])); }
		finally { self::assertSame([], $this->dav->calls); }
	}

	/** @return void A write-time conflict remains a definite refusal and is never retried with a fresh ETag. */
	public function testNativePreconditionFailureHasOneAttempt(): void {
		$this->dav->failureFor['update'] = new CalendarException('Native precondition failed', 412);
		$this->expectException(CalendarException::class);
		$this->expectExceptionCode(412);
		try { $this->cancelEffect($this->arguments()); } finally { self::assertCount(1, $this->dav->calls); }
	}

}
