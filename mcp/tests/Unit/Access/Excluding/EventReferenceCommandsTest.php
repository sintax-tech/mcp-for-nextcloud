<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventRulePayload, OccurrenceExclusionIdentity, OccurrenceNativeAdmission, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use PHPUnit\Framework\TestCase;

/** Intentional single-use admissions share the existing transaction and cannot be resurrected by undo. */
final class EventReferenceCommandsTest extends TestCase {
	/** @return void Native admission precedes the mutex; issuer differs from native owner without changing scope. */
	public function testIssueConsumeUndoThenReuseRemainsRefused(): void {
		$f = new EventRuleFixture($this);
		$issued = $this->issue($f);
		self::assertSame(['revision', 'reference', 'expiresAt'], array_keys($issued));
		self::assertSame($f->policy->now + ReceiptRestorer::RECEIPT_TTL, $issued['expiresAt']);
		$ref = $f->document->decode($f->raw())['admissionRefs'][0];
		self::assertSame('alice', $ref->owner);
		self::assertSame('native-owner', $ref->identity->baseIdentity()->subjectId);
		$consumed = $f->references->consume($issued['revision'], 'root', $issued['reference']);
		self::assertTrue($consumed['changed']);
		self::assertNotNull($consumed['receiptId']);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
		self::assertSame($ref->identity->key(), $f->document->decode($f->raw())['rules'][0]->identity->key());
		$undone = $f->undo->restore($consumed['receiptId'], $consumed['revision'], 'root', true);
		self::assertSame([], $f->document->decode($f->raw())['rules']);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
		try { $f->references->consume($undone['revision'], 'root', $issued['reference']); self::fail('Undo resurrected reference'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
	}

	/** @return void Missing, expired, consumed references and foreign revocation have the same generic refusal. */
	public function testLifetimeOwnershipAndNoIssuanceUndo(): void {
		$f = new EventRuleFixture($this);
		$issued = $this->issue($f);
		$rows = $f->policy->eventRows();
		self::assertCount(1, $rows);
		$event = $f->policy->events->find($rows[0]['id']);
		self::assertSame(EventRulePayload::REF_ISSUE, $event['payload']['action']);
		foreach ([['revoke', 'bob', $issued['reference']], ['consume', 'root', 'event-admission:' . str_repeat('f', 32)]] as [$method, $actor, $ref]) {
			try { $f->references->$method($issued['revision'], $actor, $ref); self::fail('Unavailable ref admitted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
		}
		$f->policy->now = $issued['expiresAt'];
		try { $f->references->consume($issued['revision'], 'root', $issued['reference']); self::fail('Expired ref admitted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
		self::assertSame($issued['revision'], $f->policy->revision());
		self::assertSame($rows, $f->policy->eventRows());
	}

	/** @return void Revocation applies the same strict clock window as consumption, without changing config, revision or outbox. */
	public function testExpiredOrFutureReferenceCannotBeRevoked(): void {
		foreach ([-1, ReceiptRestorer::RECEIPT_TTL, ReceiptRestorer::RECEIPT_TTL + 1] as $age) {
			$f = new EventRuleFixture($this);
			$issued = $this->issue($f);
			$raw = $f->raw(); $rows = $f->policy->eventRows();
			$f->policy->now += $age;
			try { $f->references->revoke($issued['revision'], 'alice', $issued['reference']); self::fail('Expired or future reference was revoked'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
			self::assertSame($raw, $f->raw());
			self::assertSame($issued['revision'], $f->policy->revision());
			self::assertSame($rows, $f->policy->eventRows());
		}
	}

	/** @return void An already-present rule still burns a new reference once, with audit but no artificial undo receipt. */
	public function testDuplicateAdministrativeRuleStillConsumesTheAdmission(): void {
		$f = new EventRuleFixture($this);
		$first = $this->issue($f);
		$f->references->consume($first['revision'], 'root', $first['reference']);
		$second = $this->issue($f);
		$result = $f->references->consume($second['revision'], 'root', $second['reference']);
		self::assertTrue($result['changed']);
		self::assertNull($result['receiptId']);
		self::assertCount(1, $f->document->decode($f->raw())['rules']);
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
	}

	/** @return void Revocation affects only the issuer's unconsumed reference, without removing any rule. */
	public function testOwnerCanRevokeWithoutUndoOrContentLeak(): void {
		$f = new EventRuleFixture($this);
		$issued = $this->issue($f);
		$result = $f->references->revoke($issued['revision'], 'alice', $issued['reference']);
		self::assertTrue($result['changed']);
		self::assertSame(['revision', 'changed'], array_keys($result));
		self::assertSame([], $f->document->decode($f->raw())['admissionRefs']);
		self::assertSame([], $f->document->decode($f->raw())['rules']);
	}

	/** @return void A failed consumption rolls back both the rule and reference deletion before any retry. */
	public function testConsumptionFailureLeavesReferenceAndRevisionUnchanged(): void {
		$f = new EventRuleFixture($this);
		$issued = $this->issue($f);
		$raw = $f->raw();
		$rows = $f->policy->eventRows();
		$f->policy->database->dbal->executeStatement("CREATE TRIGGER reject_reference_consume AFTER UPDATE ON test_event_config BEGIN SELECT RAISE(ABORT, 'private-owner-uid-rid'); END");
		try { $f->references->consume($issued['revision'], 'root', $issued['reference']); self::fail('Failed consume committed'); }
		catch (\OCA\Mcp\Access\Policy\PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private-owner', $error->getMessage());
		}
		self::assertSame($raw, $f->raw());
		self::assertSame($issued['revision'], $f->policy->revision());
		self::assertSame($rows, $f->policy->eventRows());
	}

	/** @param EventRuleFixture $f Existing real engine and clock. @return array Native admission issued once outside a transaction. */
	private function issue(EventRuleFixture $f): array {
		$query = new PersonalEventQuery(new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'));
		$selection = new PersonalEventSelection('shared', 'event.ics', 'sensitive-uid', $query);
		$admission = $this->createMock(OccurrenceNativeAdmission::class);
		$admission->expects(self::once())->method('admit')->with('alice', $selection)->willReturnCallback(function () use ($f) {
			self::assertFalse($f->policy->database->dbal->isTransactionActive());
			return new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'sensitive-uid', 'native-owner'), OccurrenceRecurrenceId::date('20261201'));
		});
		return $f->references->issue($f->policy->revision(), 'alice', $selection, $admission);
	}
}
