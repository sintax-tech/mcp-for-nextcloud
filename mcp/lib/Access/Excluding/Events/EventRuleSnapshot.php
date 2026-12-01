<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Complete immutable operation-local deny predicates; false still requires native ACL and all other MCP policy. */
final readonly class EventRuleSnapshot {
	/** @param list<EventExclusionIdentity> $series Complete validated series rules.
	 * @param list<OccurrenceExclusionIdentity> $occurrences Complete validated occurrence rules.
	 */
	private function __construct(private array $series, private array $occurrences) {}

	/** @param string|null $raw Complete current policy value, with genuine absence represented by null.
	 * @return self Only after the entire closed document, including every reference, has validated.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Unknown/invalid/corrupt policy never yields a partial snapshot.
	 */
	public static function fromRaw(?string $raw): self {
		$value = (new EventRuleDocument(EventRuleRegistry::calendar()))->decode($raw);
		$series = $occurrences = [];
		foreach ($value['rules'] as $rule) {
			if ($rule->identity instanceof EventExclusionIdentity) { $series[] = $rule->identity; }
			else { $occurrences[] = $rule->identity; }
		}
		return new self($series, $occurrences);
	}

	/** @param string $actorId Authenticated operation actor. @param string $ownerId Fresh native owner, never presumed equal to actor.
	 * @param string $uid Exact native UID. @return bool Whether the entire series is excluded for this actor.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Invalid operation identity.
	 */
	public function excludesSeries(string $actorId, string $ownerId, string $uid): bool {
		return (new EventExclusionMatcher())->excludes($this->series, $actorId, $ownerId, $uid);
	}

	/** @param string $actorId Operation actor. @param string $ownerId Fresh native owner. @param string $uid Native series UID.
	 * @param OccurrenceRecurrenceId $rid Original typed RID, including moved overrides.
	 * @return bool Whether a series rule OR the same original RID excludes the occurrence.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Invalid query identity.
	 */
	public function excludesOccurrence(string $actorId, string $ownerId, string $uid, OccurrenceRecurrenceId $rid): bool {
		return $this->excludesSeries($actorId, $ownerId, $uid)
			|| (new OccurrenceExclusionMatcher())->excludes($this->occurrences, $actorId, $ownerId, $uid, $rid);
	}

	/** Internal split admission only; do not serialize RIDs, counts or policy sources to an administrative response.
	 * The caller must also check series denial, then natively verify which of these protected RIDs would migrate
	 * BEFORE the first PUT. This finite policy list does not enumerate an unbounded future recurrence series.
	 * @param string $actorId Operation actor. @param string $ownerId Fresh native owner. @param string $uid Exact original series UID.
	 * @return list<OccurrenceRecurrenceId> Applicable distinct RIDs, bounded by the complete document's record limit.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Invalid query identity.
	 */
	public function applicableOccurrenceIds(string $actorId, string $ownerId, string $uid): array {
		$matcher = new EventExclusionMatcher();
		$matcher->excludes([], $actorId, $ownerId, $uid);
		$rids = [];
		foreach ($this->occurrences as $rule) {
			if ($matcher->excludes([$rule->event], $actorId, $ownerId, $uid)) { $rids[$rule->rid->key()] = $rule->rid; }
		}
		return array_values($rids);
	}
}
