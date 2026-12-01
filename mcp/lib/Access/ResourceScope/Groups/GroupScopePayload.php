<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use UnexpectedValueException;

/** Typed group-scope receipt/audit envelope; user receipt formats remain unchanged. */
final class GroupScopePayload {
	public const UPDATE = 'group_scope.update';
	public const UNDO = 'group_scope.undo';

	/** Not instantiable: canonical payload construction and validation. */
	private function __construct() {}

	/** @param string $actor Administrator UID. @param string $from Previous revision. @param string $revision New revision.
	 * @param array{gid:string,module:string,before:?array,after:?array} $change The only changed group family.
	 * @return array<string,mixed> Validated receipt payload.
	 */
	public static function receipt(string $actor, string $from, string $revision, array $change): array {
		return self::validate(PolicyEventsMapper::KIND_RECEIPT, ['v' => 1, 'actor' => $actor, 'action' => self::UPDATE,
			'fromRevision' => $from, 'revision' => $revision, 'changes' => [$change]]);
	}

	/** @param string $actor Administrator UID. @param string $from Previous revision. @param string $revision New revision.
	 * @param string|null $receiptId Receipt created by a save. @param string|null $undoOf Receipt being undone.
	 * @param list<array{gid:string,module:string,before:?array,after:?array}> $changes Only an undo embeds the changed cell.
	 * @return array<string,mixed> Validated audit payload.
	 */
	public static function audit(string $actor, string $from, string $revision, ?string $receiptId, ?string $undoOf, array $changes = []): array {
		return self::validate(PolicyEventsMapper::KIND_AUDIT, ['v' => 1, 'actor' => $actor, 'action' => $undoOf === null ? self::UPDATE : self::UNDO,
			'fromRevision' => $from, 'revision' => $revision, 'receiptId' => $receiptId, 'undoOf' => $undoOf, 'changes' => $changes]);
	}

	/**
	 * @param string $kind Receipt or audit kind.
	 * @param array<array-key,mixed> $payload Candidate stored payload.
	 * @return array<string,mixed> The same payload, only after full validation.
	 * @throws UnexpectedValueException On any shape, identity, action or revision mismatch.
	 */
	public static function validate(string $kind, array $payload): array {
		try {
			$receipt = $kind === PolicyEventsMapper::KIND_RECEIPT;
			$keys = $receipt ? ['v', 'actor', 'action', 'fromRevision', 'revision', 'changes']
				: ['v', 'actor', 'action', 'fromRevision', 'revision', 'changes', 'receiptId', 'undoOf'];
			$actual = array_keys($payload); sort($actual); sort($keys);
			if ((!$receipt && $kind !== PolicyEventsMapper::KIND_AUDIT) || $actual !== $keys || $payload['v'] !== 1
				|| !is_string($payload['actor']) || !is_string($payload['fromRevision']) || !is_string($payload['revision'])
				|| DecimalCounter::increment($payload['fromRevision']) !== $payload['revision']
				|| !is_array($payload['changes']) || !array_is_list($payload['changes'])) { throw new \InvalidArgumentException(); }
			IdentityKey::user($payload['actor']);
			$undo = $payload['action'] === self::UNDO;
			if ($payload['action'] !== self::UPDATE && !$undo) { throw new \InvalidArgumentException(); }
			if ($receipt) {
				if ($undo || count($payload['changes']) !== 1) { throw new \InvalidArgumentException(); }
			} elseif ($undo) {
				if ($payload['receiptId'] !== null || !is_string($payload['undoOf']) || !PolicyEventsMapper::validId($payload['undoOf'])
					|| count($payload['changes']) !== 1) { throw new \InvalidArgumentException(); }
			} elseif ($payload['undoOf'] !== null || !is_string($payload['receiptId']) || !PolicyEventsMapper::validId($payload['receiptId'])
				|| $payload['changes'] !== []) { throw new \InvalidArgumentException(); }
			foreach ($payload['changes'] as $change) { self::change($change, $payload['revision']); }
		} catch (\InvalidArgumentException|\TypeError $e) { throw new UnexpectedValueException('Invalid group scope event payload', previous: $e); }
		return $payload;
	}

	/** @param mixed $change Stored group change. @param string $revision Validated policy revision.
	 * @return void @throws \InvalidArgumentException For a non-canonical or ineffective change.
	 */
	private static function change(mixed $change, string $revision): void {
		if (!is_array($change)) { throw new \InvalidArgumentException(); }
		$keys = array_keys($change); sort($keys);
		if ($keys !== ['after', 'before', 'gid', 'module'] || !is_string($change['gid']) || !is_string($change['module'])
			|| $change['before'] === $change['after']) { throw new \InvalidArgumentException(); }
		foreach (['before', 'after'] as $side) {
			new GroupScope($change['gid'], $change['module'], $revision, $change[$side] ?? []);
		}
	}
}
