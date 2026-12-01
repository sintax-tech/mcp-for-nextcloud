<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventAdmissionReference, EventExclusionIdentity, EventExclusionRule, EventRuleDocument,
	EventRulePayload, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId, OccurrenceRuleCodec};
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/** Internal Calendar receipts retain ownership but can change only their own layer and never resurrect references. */
final class EventRulePayloadTest extends TestCase {
	/** @return void A personal event receipt has exact revisions, action and complete internal snapshots. */
	public function testPersonalReceiptValidatesWithoutPromotingTheActor(): void {
		$after = $this->raw([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1)]);
		$payload = EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', null, $after);
		self::assertSame('alice', $payload['actor']);
		self::assertSame($after, $payload['changes'][0]['after']);
		self::assertSame('excluded_calendar_objects', $payload['changes'][0]['key']);
		self::assertSame($payload, EventRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
	}

	/** @return void Personal commands cannot create another actor's mark or modify administrative rules. */
	public function testPersonalReceiptRefusesOtherActorsAndAdministrativeLayers(): void {
		foreach ([EventExclusionIdentity::personal('bob', 'uid'), EventExclusionIdentity::administrative('scheduled', 'uid', null)] as $identity) {
			$raw = $this->raw([new EventExclusionRule(str_repeat('a', 32), $identity, 1)]);
			foreach ([null, $raw] as $before) {
				try {
					EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', $before, $before === null ? $raw : null);
					self::fail('Personal receipt changed another actor or administrative protection');
				} catch (UnexpectedValueException $error) { self::assertNull($error->getPrevious()); }
			}
		}
	}

	/** @return void Scope cannot be rewritten by changing an existing opaque rule's identity in place. */
	public function testExistingRuleCannotBeRepointedByAReceipt(): void {
		$before = $this->raw([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'old'), 1)]);
		$after = $this->raw([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'new'), 1)]);
		$this->expectException(UnexpectedValueException::class);
		EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', $before, $after);
	}

	/** @return void Admission consumption and the matching administrative rule share one valid snapshot change. */
	public function testAdministrativeOccurrenceConsumptionIsBoundToTheAdmittedIdentity(): void {
		$identity = $this->occurrence();
		$reference = new EventAdmissionReference('event-admission:' . str_repeat('b', 32), 'issuer', $identity, 1);
		$before = $this->raw([], [$reference]);
		$after = $this->raw([new EventExclusionRule(str_repeat('a', 32), $identity, 2)]);
		$payload = EventRulePayload::receipt('root', EventRulePayload::ADMIN_UPDATE, '1', '2', $before, $after);
		self::assertSame($payload, EventRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
		$wrong = $this->raw([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::administrative('scheduled', 'other', null), 2)]);
		$this->expectException(UnexpectedValueException::class);
		EventRulePayload::receipt('root', EventRulePayload::ADMIN_UPDATE, '1', '2', $before, $wrong);
	}

	/** @return void Undo only restores rules; a consumed admission reference cannot be recreated from old snapshots. */
	public function testUndoRefusesResurrectionOfConsumedAdmissionReferences(): void {
		$identity = $this->occurrence();
		$reference = new EventAdmissionReference('event-admission:' . str_repeat('b', 32), 'issuer', $identity, 1);
		$current = $this->raw([new EventExclusionRule(str_repeat('a', 32), $identity, 2)]);
		$undo = EventRulePayload::audit('root', EventRulePayload::ADMIN_UNDO, '2', '3', null, str_repeat('c', 32),
			[EventRulePayload::change($current, $this->raw([]))]);
		self::assertSame($undo, EventRulePayload::validate(PolicyEventsMapper::KIND_AUDIT, $undo));
		$this->expectException(UnexpectedValueException::class);
		EventRulePayload::audit('root', EventRulePayload::ADMIN_UNDO, '2', '3', null, str_repeat('c', 32),
			[EventRulePayload::change($current, $this->raw([], [$reference]))]);
	}

	/** @return void Issuance/revocation belong to the emitter and are audit-only operations, without undo receipts. */
	public function testReferenceActionsCannotBecomeUndoableOrChangeRules(): void {
		$reference = new EventAdmissionReference('event-admission:' . str_repeat('b', 32), 'issuer', $this->occurrence(), 1);
		$before = $this->raw([]);
		$after = $this->raw([], [$reference]);
		$issue = EventRulePayload::audit('issuer', EventRulePayload::REF_ISSUE, '1', '2', null, null, [EventRulePayload::change($before, $after)]);
		self::assertSame($issue, EventRulePayload::validate(PolicyEventsMapper::KIND_AUDIT, $issue));
		try {
			EventRulePayload::audit('other', EventRulePayload::REF_REVOKE, '2', '3', null, null, [EventRulePayload::change($after, $before)]);
			self::fail('Foreign reference revoked');
		} catch (UnexpectedValueException) {}
		$this->expectException(UnexpectedValueException::class);
		EventRulePayload::receipt('issuer', EventRulePayload::REF_ISSUE, '1', '2', $before, $after);
	}

	/** @return void Recorded expiration permits only expired-reference housekeeping alongside the real actor-owned mutation. */
	public function testPruningTimestampCannotRemoveAnotherLiveReference(): void {
		$now = 1000;
		$ref = new EventAdmissionReference('event-admission:' . str_repeat('b', 32), 'other', $this->occurrence(), $now - \OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer::RECEIPT_TTL);
		$rule = new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), $now);
		$before = $this->raw([], [$ref]); $after = $this->raw([$rule]);
		$payload = EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', $before, $after, $now);
		self::assertSame($now, $payload['changes'][0]['prunedAt']);
		$this->expectException(UnexpectedValueException::class);
		EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', $before, $after, $now - 1);
	}

	/** @return void Unknown/extra headers, actions and malformed snapshots never gain event-family validation. */
	public function testStrictEnvelopeRejectsUnknownFieldsAndActions(): void {
		$raw = $this->raw([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1)]);
		$valid = EventRulePayload::receipt('alice', EventRulePayload::PERSONAL_UPDATE, '1', '2', null, $raw);
		foreach ([['owner' => 'SECRET'], ['action' => 'event_exclusions.personal.unknown'], ['revision' => '3']] as $change) {
			try { EventRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, array_replace($valid, $change)); self::fail('Invalid receipt accepted'); }
			catch (UnexpectedValueException $error) {
				self::assertNull($error->getPrevious());
				self::assertStringNotContainsString('SECRET', $error->getMessage());
			}
		}
	}

	/** @return OccurrenceExclusionIdentity Native-admitted synthetic administrative occurrence, not a personal mark. */
	private function occurrence(): OccurrenceExclusionIdentity {
		return new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'uid', 'native-owner'), OccurrenceRecurrenceId::date('20260101'));
	}

	/** @param array $rules Typed synthetic rules. @param array $references Intentional synthetic references.
	 * @return string Same closed two-codec document used by the production family validator.
	 */
	private function raw(array $rules, array $references = []): string {
		return (new EventRuleDocument(new EventRuleRegistry([new OccurrenceRuleCodec()])))->encode($rules, $references);
	}
}
