<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use TypeError;
use UnexpectedValueException;

/** Strict collection-only event envelope: no user cells and no unrelated global configuration undo. */
final class CollectionExclusionReceipt {
	public const UPDATE = 'collections.update';
	public const UNDO = 'collections.undo';

	/** Not instantiable: constructs and validates only this event family. */
	private function __construct() {}

	/**
	 * @param string $actor Administrator UID.
	 * @param string $from Previous policy revision.
	 * @param string $revision Committed revision, exactly one greater.
	 * @param string|null $before Exact previous config; null means the key was absent.
	 * @param string|null $after Exact new config; null means removal of the key.
	 * @return array<string,mixed> Strict typed receipt preserving the two raw presence states.
	 * @throws UnexpectedValueException When any identity, revision or snapshot is invalid.
	 */
	public static function receipt(string $actor, string $from, string $revision, ?string $before, ?string $after): array {
		return self::validate(PolicyEventsMapper::KIND_RECEIPT, ['v' => 1, 'actor' => $actor, 'action' => self::UPDATE,
			'fromRevision' => $from, 'revision' => $revision,
			'changes' => [['key' => CollectionExclusionStore::CONFIG_KEY, 'before' => $before, 'after' => $after]]]);
	}

	/**
	 * @param string $actor Administrator UID.
	 * @param string $from Previous policy revision.
	 * @param string $revision Committed revision.
	 * @param string|null $receiptId Receipt created by the update; null for undo.
	 * @param string|null $undoOf Original receipt for undo; null for update.
	 * @param list<array{key:string,before:?string,after:?string}> $changes Undo's exact changed setting; empty for update.
	 * @return array<string,mixed> Audit referring to its receipt or carrying the undo change.
	 * @throws UnexpectedValueException When the event is not this exact audit family.
	 */
	public static function audit(string $actor, string $from, string $revision, ?string $receiptId, ?string $undoOf, array $changes = []): array {
		return self::validate(PolicyEventsMapper::KIND_AUDIT, ['v' => 1, 'actor' => $actor,
			'action' => $undoOf === null ? self::UPDATE : self::UNDO, 'fromRevision' => $from, 'revision' => $revision,
			'receiptId' => $receiptId, 'undoOf' => $undoOf, 'changes' => $changes]);
	}

	/**
	 * @param string $kind Only receipt or audit.
	 * @param array<array-key,mixed> $payload Stored event candidate.
	 * @return array<string,mixed> Same payload after every field and raw snapshot passes validation.
	 * @throws UnexpectedValueException On unsupported keys, actions, revisions or config contents.
	 */
	public static function validate(string $kind, array $payload): array {
		try {
			$receipt = $kind === PolicyEventsMapper::KIND_RECEIPT;
			$keys = ['v', 'actor', 'action', 'fromRevision', 'revision', 'changes'];
			if (!$receipt) { $keys = [...$keys, 'receiptId', 'undoOf']; }
			if ((!$receipt && $kind !== PolicyEventsMapper::KIND_AUDIT) || !self::fields($payload, $keys)
				|| $payload['v'] !== 1 || !is_string($payload['actor'])
				|| !is_string($payload['fromRevision']) || !is_string($payload['revision'])
				|| DecimalCounter::increment($payload['fromRevision']) !== $payload['revision']
				|| !is_array($payload['changes']) || !array_is_list($payload['changes'])) { throw new InvalidArgumentException(); }
			IdentityKey::user($payload['actor']);
			$undo = $payload['action'] === self::UNDO;
			if ($payload['action'] !== self::UPDATE && !$undo) { throw new InvalidArgumentException(); }
			if ($receipt) {
				if ($undo || count($payload['changes']) !== 1) { throw new InvalidArgumentException(); }
			} elseif ($undo) {
				if ($payload['receiptId'] !== null || !is_string($payload['undoOf']) || !PolicyEventsMapper::validId($payload['undoOf'])
					|| count($payload['changes']) !== 1) { throw new InvalidArgumentException(); }
			} elseif ($payload['undoOf'] !== null || !is_string($payload['receiptId']) || !PolicyEventsMapper::validId($payload['receiptId'])
				|| $payload['changes'] !== []) { throw new InvalidArgumentException(); }
			foreach ($payload['changes'] as $change) { self::change($change); }
		} catch (InvalidArgumentException|TypeError|PolicyUnavailable $failure) {
			throw new UnexpectedValueException('Invalid collection exclusion event payload', previous: $failure);
		}
		return $payload;
	}

	/**
	 * @param mixed $change Exactly one config setting with no UID or native content fields.
	 * @return void Snapshots are completely validated even when their target identity does not match a query.
	 * @throws InvalidArgumentException|PolicyUnavailable When a cell or its snapshots are invalid.
	 */
	private static function change(mixed $change): void {
		if (!is_array($change) || !self::fields($change, ['key', 'before', 'after'])
			|| $change['key'] !== CollectionExclusionStore::CONFIG_KEY || $change['before'] === $change['after']) {
			throw new InvalidArgumentException();
		}
		foreach (['before', 'after'] as $side) {
			if ($change[$side] === null) { continue; }
			if (!is_string($change[$side])) { throw new InvalidArgumentException(); }
			CollectionExclusionStore::identities($change[$side]);
		}
	}

	/** @param array $value Candidate envelope or change. @param list<string> $keys Exact permitted keys.
	 * @return bool No missing or extra metadata is accepted.
	 */
	private static function fields(array $value, array $keys): bool {
		$actual = array_keys($value);
		sort($actual);
		sort($keys);
		return $actual === $keys;
	}
}
