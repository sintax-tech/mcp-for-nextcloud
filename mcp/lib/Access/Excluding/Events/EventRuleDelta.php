<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;

/** Validate one policy inverse without crossing private layers or resurrecting consumed admission references. */
final class EventRuleDelta {
	/** Not instantiable: pure validation inside receipt construction/loading. */
	private function __construct() {}

	/** @param string $action Exact Calendar policy action. @param string $actor Internal owning actor.
	 * @param string|null $before Complete previous snapshot. @param string|null $after Complete next snapshot.
	 * @param int|null $prunedAt Recorded mutex clock; only additional references already expired at this time may disappear.
	 * @return void @throws InvalidArgumentException For a no-op, foreign-layer change or incompatible reference mutation.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable For any invalid complete document.
	 */
	public static function validate(string $action, string $actor, ?string $before, ?string $after, ?int $prunedAt = null): void {
		if ($before === $after) { throw new InvalidArgumentException(); }
		$document = new EventRuleDocument(EventRuleRegistry::calendar());
		$a = $document->decode($before);
		$b = $document->decode($after);
		$rules = self::changes($a['rules'], $b['rules'], false);
		$refs = self::changes($a['admissionRefs'], $b['admissionRefs'], true);
		$refs['removed'] = array_values(array_filter($refs['removed'], static fn ($ref): bool => $prunedAt === null || $ref->createdAt + ReceiptRestorer::RECEIPT_TTL > $prunedAt));
		$ruleCount = count($rules['added']) + count($rules['removed']);
		$refCount = count($refs['added']) + count($refs['removed']);
		if (in_array($action, [EventRulePayload::REF_ISSUE, EventRulePayload::REF_REVOKE, EventRulePayload::REF_CONSUME], true)) {
			if ($ruleCount !== 0 || $refCount !== 1) { throw new InvalidArgumentException(); }
			$adding = $action === EventRulePayload::REF_ISSUE;
			$reference = $adding ? ($refs['added'][0] ?? null) : ($refs['removed'][0] ?? null);
			if ($reference === null || ($action !== EventRulePayload::REF_CONSUME && $reference->owner !== $actor)) {
				throw new InvalidArgumentException();
			}
			return;
		}
		if ($ruleCount !== 1) { throw new InvalidArgumentException(); }
		if (in_array($action, [EventRulePayload::PERSONAL_UPDATE, EventRulePayload::PERSONAL_UNDO], true)) {
			if ($refCount !== 0) { throw new InvalidArgumentException(); }
			foreach ([...$rules['added'], ...$rules['removed']] as $rule) {
				$base = $rule->identity->baseIdentity();
				if ($base->kind !== EventExclusionIdentity::PERSONAL || $base->subjectId !== $actor) { throw new InvalidArgumentException(); }
			}
			return;
		}
		if ($action === EventRulePayload::ADMIN_UNDO) {
			if ($refCount !== 0) { throw new InvalidArgumentException(); }
			return;
		}
		if ($action !== EventRulePayload::ADMIN_UPDATE) { throw new InvalidArgumentException(); }
		foreach ($rules['added'] as $rule) {
			if ($rule->identity->baseIdentity()->kind === EventExclusionIdentity::PERSONAL) { throw new InvalidArgumentException(); }
		}
		// Direct administrative input or removal never changes refs. Consuming one may add only its exact identity.
		if ($refCount === 0) { return; }
		if ($refCount !== 1 || count($refs['removed']) !== 1 || count($rules['added']) !== 1
			|| $refs['removed'][0]->identity->key() !== $rules['added'][0]->identity->key()) {
			throw new InvalidArgumentException();
		}
	}

	/** @param array $before Complete typed records. @param array $after Complete typed records.
	 * @param bool $references Whether records use reference namespace/owner rather than rule IDs.
	 * @return array{added:array,removed:array} Exact additions/removals; a record cannot be repointed in place.
	 * @throws InvalidArgumentException For an identity, owner or creation-time rewrite under an existing ID.
	 */
	private static function changes(array $before, array $after, bool $references): array {
		$a = $b = [];
		foreach ($before as $row) { $a[$references ? $row->ref : $row->id] = $row; }
		foreach ($after as $row) { $b[$references ? $row->ref : $row->id] = $row; }
		foreach (array_intersect_key($a, $b) as $id => $row) {
			$other = $b[$id];
			if ($row->identity->key() !== $other->identity->key() || $row->createdAt !== $other->createdAt
				|| ($references && $row->owner !== $other->owner) || (!$references && $row->pointer != $other->pointer)) { throw new InvalidArgumentException(); }
		}
		return ['added' => array_values(array_diff_key($b, $a)), 'removed' => array_values(array_diff_key($a, $b))];
	}
}
