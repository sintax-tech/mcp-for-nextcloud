<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use Throwable;
use UnexpectedValueException;

/** Exact Calendar participant envelope: ownership is internal, while audit/public views use opaque projections. */
final class EventRulePayload {
	public const PERSONAL_UPDATE = 'event_exclusions.personal.update';
	public const PERSONAL_UNDO = 'event_exclusions.personal.undo';
	public const ADMIN_UPDATE = 'event_exclusions.admin.update';
	public const ADMIN_UNDO = 'event_exclusions.admin.undo';
	public const REF_ISSUE = 'event_exclusions.references.issue';
	public const REF_REVOKE = 'event_exclusions.references.revoke';
	public const REF_CONSUME = 'event_exclusions.admin.consume';
	public const UPDATES = [self::PERSONAL_UPDATE, self::ADMIN_UPDATE];
	public const UNDOS = [self::PERSONAL_UNDO, self::ADMIN_UNDO];
	public const REFERENCES = [self::REF_ISSUE, self::REF_REVOKE, self::REF_CONSUME];

	/** Not instantiable: pure complete event construction/validation. */
	private function __construct() {}

	/** @param string $actor Internal session owner. @param string $action Exact personal/admin update action.
	 * @param string $from Prior policy revision. @param string $revision Exactly next revision.
	 * @param string|null $before Complete previous raw envelope. @param string|null $after Complete next envelope.
	 * @return array<string,mixed> Internal actor-bound receipt; never serialize snapshots into a public response.
	 * @throws UnexpectedValueException For any invalid header, layer, inverse or complete snapshot.
	 */
	public static function receipt(string $actor, string $action, string $from, string $revision, ?string $before, ?string $after): array {
		return self::validate(PolicyEventsMapper::KIND_RECEIPT, ['v' => 1, 'actor' => $actor, 'action' => $action,
			'fromRevision' => $from, 'revision' => $revision, 'changes' => [self::change($before, $after)]]);
	}

	/** @param string $actor Internal session actor. @param string $action Exact Calendar update/undo/reference action.
	 * @param string $from Prior revision. @param string $revision Exactly next revision.
	 * @param string|null $receiptId Opaque linked update receipt. @param string|null $undoOf Opaque original for undo.
	 * @param array $changes Empty for receipt-linked update; one complete config change for undo or reference audit.
	 * @return array<string,mixed> Internal audit event, projected by PolicyAuditContext after validation.
	 * @throws UnexpectedValueException For invalid or cross-layer events, without a private exception chain.
	 */
	public static function audit(string $actor, string $action, string $from, string $revision, ?string $receiptId, ?string $undoOf, array $changes = []): array {
		return self::validate(PolicyEventsMapper::KIND_AUDIT, ['v' => 1, 'actor' => $actor, 'action' => $action,
			'fromRevision' => $from, 'revision' => $revision, 'receiptId' => $receiptId, 'undoOf' => $undoOf, 'changes' => $changes]);
	}

	/** @param string|null $before Exact previous value. @param string|null $after Exact next value.
	 * @return array{key:string,before:?string,after:?string} Only the Calendar exclusion key, no fake user subject.
	 */
	public static function change(?string $before, ?string $after): array {
		return ['key' => EventRuleConfig::KEY, 'before' => $before, 'after' => $after];
	}

	/** @param string $kind Receipt or audit only. @param array $payload Complete stored/untrusted event.
	 * @return array<string,mixed> Unchanged payload after exact header and complete typed delta validation.
	 * @throws UnexpectedValueException Uniform rejection, without native content or previous exceptions.
	 */
	public static function validate(string $kind, array $payload): array {
		try {
			$receipt = $kind === PolicyEventsMapper::KIND_RECEIPT;
			if (!$receipt && $kind !== PolicyEventsMapper::KIND_AUDIT) { throw new InvalidArgumentException(); }
			$keys = ['v', 'actor', 'action', 'fromRevision', 'revision', 'changes'];
			if (!$receipt) { $keys = [...$keys, 'receiptId', 'undoOf']; }
			self::fields($payload, $keys);
			if ($payload['v'] !== 1 || !is_string($payload['actor']) || !is_string($payload['action'])
				|| !is_string($payload['fromRevision']) || !is_string($payload['revision'])
				|| DecimalCounter::increment($payload['fromRevision']) !== $payload['revision']
				|| !is_array($payload['changes']) || !array_is_list($payload['changes'])) { throw new InvalidArgumentException(); }
			IdentityKey::user($payload['actor']);
			$update = in_array($payload['action'], self::UPDATES, true);
			$undo = in_array($payload['action'], self::UNDOS, true);
			$reference = in_array($payload['action'], self::REFERENCES, true);
			if ($receipt) {
				if (!$update || count($payload['changes']) !== 1) { throw new InvalidArgumentException(); }
			} elseif ($update) {
				if (!is_string($payload['receiptId']) || !PolicyEventsMapper::validId($payload['receiptId'])
					|| $payload['undoOf'] !== null || $payload['changes'] !== []) { throw new InvalidArgumentException(); }
			} elseif ($undo) {
				if ($payload['receiptId'] !== null || !is_string($payload['undoOf']) || !PolicyEventsMapper::validId($payload['undoOf'])
					|| count($payload['changes']) !== 1) { throw new InvalidArgumentException(); }
			} elseif ($reference) {
				if ($payload['receiptId'] !== null || $payload['undoOf'] !== null || count($payload['changes']) !== 1) { throw new InvalidArgumentException(); }
			} else { throw new InvalidArgumentException(); }
			foreach ($payload['changes'] as $change) {
				if (!is_array($change)) { throw new InvalidArgumentException(); }
				self::fields($change, ['key', 'before', 'after']);
				if ($change['key'] !== EventRuleConfig::KEY || ($change['before'] !== null && !is_string($change['before']))
					|| ($change['after'] !== null && !is_string($change['after']))) { throw new InvalidArgumentException(); }
				EventRuleDelta::validate($payload['action'], $payload['actor'], $change['before'], $change['after']);
			}
		} catch (Throwable) { throw new UnexpectedValueException('Invalid event exclusion payload'); }
		return $payload;
	}

	/** @param array $value Candidate envelope/change. @param list<string> $expected Exact allowed fields.
	 * @return void @throws InvalidArgumentException For any missing/extra key.
	 */
	private static function fields(array $value, array $expected): void {
		$actual = array_keys($value);
		sort($actual);
		sort($expected);
		if ($actual !== $expected) { throw new InvalidArgumentException(); }
	}
}
