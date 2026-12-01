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
