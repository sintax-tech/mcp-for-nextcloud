<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventAdmissionReference, EventExclusionIdentity, OccurrenceExclusionIdentity, OccurrenceNativeAdmission, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use PHPUnit\Framework\TestCase;

/** One account cannot exhaust shared Calendar capacity; pruning and admission share the existing mutex. */
final class EventRuleCapacityTest extends TestCase {
	/** @return void Repeating explicit admission still verifies natively, but stores one live reference and one audit only. */
	public function testTwoThousandAndOneIssuesForOneTargetAreIdempotent(): void {
		$f = new EventRuleFixture($this);
		$first = $this->issue($f, 'uid');
		for ($i = 0; $i < 2000; ++$i) self::assertSame($first, $this->issue($f, 'uid'));
		self::assertCount(1, $f->document->decode($f->raw())['admissionRefs']);
		self::assertCount(1, $f->policy->eventRows());
	}

	/** @return void At the live-owner quota, an existing target remains idempotent and a new one rolls back uniformly. */
	public function testReferenceQuotaLeavesCapacityForAnotherOwner(): void {
		$f = new EventRuleFixture($this);
		for ($i = 0; $i < 50; ++$i) $this->issue($f, 'uid-' . $i);
		$before = $f->raw(); $revision = $f->policy->revision(); $rows = $f->policy->eventRows();
		$this->issue($f, 'uid-0');
		try { $this->issue($f, 'excess'); self::fail('Owner exhausted shared capacity'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
		self::assertSame($before, $f->raw()); self::assertSame($revision, $f->policy->revision()); self::assertSame($rows, $f->policy->eventRows());
		$this->issue($f, 'another-owner', 'bob');
		self::assertCount(51, $f->document->decode($f->raw())['admissionRefs']);
	}

	/** @return void A full expired envelope is recoverable by an ordinary mutation, before the encoder checks capacity. */
	public function testExpiredReferencesArePrunedBeforeTheCapacityCheck(): void {
		$f = new EventRuleFixture($this); $refs = [];
		for ($i = 0; $i < 2000; ++$i) $refs[] = new EventAdmissionReference('event-admission:' . sprintf('%032x', $i + 1), 'alice', $this->identity('old-' . $i), $f->policy->now - ReceiptRestorer::RECEIPT_TTL);
		$f->seed($f->document->encode([], $refs));
		$this->issue($f, 'fresh');
		self::assertCount(1, $f->document->decode($f->raw())['admissionRefs']);
		$event = $f->policy->events->find($f->policy->eventRows()[0]['id']);
		self::assertLessThan(1500, strlen(json_encode($event['payload'])));
	}

	/** @return void Personal quotas apply to the actor across series and occurrences, without consuming global capacity. */
	public function testPersonalMarkQuotaIsActorBoundAndIdempotenceComesFirst(): void {
		$f = new EventRuleFixture($this);
		for ($i = 0; $i < 100; ++$i) $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'uid-' . $i), static fn () => null);
		$r = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'uid-0'), static fn () => null);
		self::assertFalse($r['changed']); $before = $f->raw();
		try { $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'excess'), static fn () => null); self::fail('Actor exhausted common capacity'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event rule unavailable', $error->getMessage()); }
		self::assertSame($before, $f->raw());
		$f->commands->addPersonal($f->policy->revision(), 'bob', EventExclusionIdentity::personal('bob', 'uid-0'), static fn () => null);
		self::assertCount(101, $f->document->decode($f->raw())['rules']);
	}

	/** @return void One oversized native UID cannot evade record quotas and fill the global byte envelope. */
	public function testActorByteQuotaRejectsLargeReferenceAndPersonalUidGenerically(): void {
		foreach (['reference', 'personal'] as $kind) {
			$f = new EventRuleFixture($this); $uid = str_repeat('x', 70000);
			try {
				if ($kind === 'reference') $this->issue($f, $uid);
				else $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', $uid), static fn () => null);
				self::fail('Actor consumed the shared byte envelope with one record');
			} catch (InvalidArgumentException $error) {
				self::assertSame($kind === 'reference' ? 'Event reference unavailable' : 'Event rule unavailable', $error->getMessage());
			}
			self::assertNull($f->raw()); self::assertSame([], $f->policy->eventRows());
		}
	}

	/** @return void A rule mutation prunes expired refs atomically and its receipt cannot resurrect them on undo. */
	public function testRuleReceiptRecordsPruningAndUndoNeverRestoresExpiredReferences(): void {
		$f = new EventRuleFixture($this);
		$ref = new EventAdmissionReference('event-admission:' . str_repeat('f', 32), 'other-owner', $this->identity('old'), $f->policy->now - ReceiptRestorer::RECEIPT_TTL);
		$f->seed($f->document->encode([], [$ref]));
		$change = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'uid'), static fn () => null);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
		$receipt = $f->policy->events->find($change['receiptId']);
		self::assertSame($f->policy->now, $receipt['payload']['changes'][0]['prunedAt']);
		$f->undo->restore($change['receiptId'], $change['revision'], 'alice', false);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
	}

	/** @return void Issuance audit stores only its own delta, never a second copy of other actors' unchanged rules. */
	public function testReferenceAuditDoesNotCopyTheSharedDocument(): void {
		$f = new EventRuleFixture($this); $rules = [];
		for ($i = 0; $i < 100; ++$i) $rules[] = new \OCA\Mcp\Access\Excluding\Events\EventExclusionRule(sprintf('%032x', $i + 1), EventExclusionIdentity::administrative('scheduled', 'unrelated-' . $i, null), 1);
		$f->seed($f->document->encode($rules, []));
		$this->issue($f, 'fresh');
		$event = $f->policy->events->find($f->policy->eventRows()[0]['id']);
		self::assertLessThan(1500, strlen(json_encode($event['payload'])));
		self::assertStringNotContainsString('unrelated-', json_encode($event['payload']));
		self::assertCount(100, $f->document->decode($f->raw())['rules']);
	}

	/** @return void Pruning, duplicate admission and expiration decisions share one mutex timestamp, not independent clock ticks. */
	public function testReferenceLifetimeUsesOneClockReadPerMutation(): void {
		$f = new EventRuleFixture($this);
		$first = $this->issue($f, 'uid'); self::assertSame(1, $f->clockReads);
		self::assertSame($first, $this->issue($f, 'uid')); self::assertSame(2, $f->clockReads);
		$f->policy->now = $first['expiresAt'];
		$next = $this->issue($f, 'uid'); self::assertSame(3, $f->clockReads);
		self::assertNotSame($first['reference'], $next['reference']);
		self::assertCount(1, $f->document->decode($f->raw())['admissionRefs']);
	}

	/** @return void The 64 KiB budget combines both personal marks and references; neither family grants a second budget. */
	public function testEncodedQuotaCombinesBothFamiliesAndDoesNotLimitAdministrativeUid(): void {
		foreach (['mark-first', 'reference-first'] as $order) {
			$f = new EventRuleFixture($this); $uid = str_repeat('x', 35000);
			if ($order === 'mark-first') $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'mark-' . $uid), static fn () => null);
			else $this->issue($f, 'reference-' . $uid);
			$raw = $f->raw(); $revision = $f->policy->revision(); $rows = $f->policy->eventRows();
			try {
				if ($order === 'mark-first') $this->issue($f, 'reference-' . $uid);
				else $f->commands->addPersonal($revision, 'alice', EventExclusionIdentity::personal('alice', 'mark-' . $uid), static fn () => null);
				self::fail('Reference and personal mark used separate byte budgets');
			} catch (InvalidArgumentException $error) {
				self::assertSame($order === 'mark-first' ? 'Event reference unavailable' : 'Event rule unavailable', $error->getMessage());
			}
			self::assertSame($raw, $f->raw()); self::assertSame($revision, $f->policy->revision()); self::assertSame($rows, $f->policy->eventRows());
		}
		$f = new EventRuleFixture($this); $uid = str_repeat('a', 70000);
		$f->commands->addAdministrative($f->policy->revision(), 'root', EventExclusionIdentity::administrative('scheduled', $uid, null));
		self::assertSame($uid, $f->document->decode($f->raw())['rules'][0]->identity->baseIdentity()->uid);
	}

	/** @return void A still-live undo receipt cannot restore an admission that expires between the mark and its undo. */
	public function testUndoPrunesReferencesThatExpireAfterReceiptCreation(): void {
		$f = new EventRuleFixture($this);
		$ref = new EventAdmissionReference('event-admission:' . str_repeat('e', 32), 'alice', $this->identity('near-expiry'), $f->policy->now - ReceiptRestorer::RECEIPT_TTL + 10);
		$f->seed($f->document->encode([], [$ref]));
		$mark = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'uid'), static fn () => null);
		self::assertCount(1, $f->document->decode($f->raw())['admissionRefs']);
		$f->policy->now += 10;
		$f->undo->restore($mark['receiptId'], $mark['revision'], 'alice', false);
		self::assertSame(['rules' => [], 'admissionRefs' => []], $f->document->decode($f->raw()));
	}

	/** @param EventRuleFixture $f Shared engine. @param string $uid Selected UID. @param string $actor Issuer. @return array Issuance result after fresh native admission. */
	private function issue(EventRuleFixture $f, string $uid, string $actor = 'alice'): array {
		$selection = new PersonalEventSelection('calendar', 'event.ics', $uid, new PersonalEventQuery(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-02')));
		$admission = $this->createMock(OccurrenceNativeAdmission::class);
		$admission->expects(self::once())->method('admit')->willReturnCallback(function () use ($f, $uid) {
			self::assertFalse($f->policy->database->dbal->isTransactionActive()); return $this->identity($uid);
		});
		return $f->references->issue($f->policy->revision(), $actor, $selection, $admission);
	}

	/** @param string $uid Exact UID. @return OccurrenceExclusionIdentity Native-admitted administrative identity fixture. */
	private function identity(string $uid): OccurrenceExclusionIdentity {
		return new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', $uid, 'owner'), OccurrenceRecurrenceId::date('20261201'));
	}
}
