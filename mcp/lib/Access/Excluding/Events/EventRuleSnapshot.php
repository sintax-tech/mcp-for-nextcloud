<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;
use Throwable;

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

	/** @return bool Only common admin rules need fresh native owner metadata for ambiguous hashed reminders. */
	public function notificationNeedsOwners(): bool {
		foreach ([...$this->series, ...$this->occurrences] as $identity) {
			if ($identity->baseIdentity()->kind === EventExclusionIdentity::ADMIN_OWNER) { return true; }
		}
		return false;
	}

	/** @param string $actor Inbox actor. @param list<string> $owners Completely resolved native possible owners.
	 * @return bool Any applicable item policy makes an unresolved reminder origin closed.
	 * @throws PolicyUnavailable Invalid actor/native metadata.
	 */
	public function hasApplicableNotificationRules(string $actor, array $owners): bool { return $this->notificationRules($actor, $owners) !== []; }

	/** @param string $actor Inbox actor. @param string $hash Exact native lowercase sha256(UID).
	 * @param list<string> $owners Completely resolved native owners, not a caller's authority claim.
	 * @return bool Matching rule suppresses the whole reminder since native notification has no owner/RID.
	 * @throws PolicyUnavailable Invalid hash/identity, never a permissive partial decision.
	 */
	public function excludesNotificationHash(string $actor, string $hash, array $owners): bool {
		if (preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) { throw new PolicyUnavailable('Calendar reminder policy unavailable'); }
		foreach ($this->notificationRules($actor, $owners) as $rule) { if (hash_equals(hash('sha256', $rule->uid), $hash)) { return true; } }
		return false;
	}

	/** @param string $actor Inbox actor. @param list<string> $owners Native possible owners.
	 * @return list<EventExclusionIdentity> Internal applicable bases, never projected or counted publicly.
	 * @throws PolicyUnavailable Invalid actor/native metadata.
	 */
	private function notificationRules(string $actor, array $owners): array {
		try {
			IdentityKey::user($actor);
			if (!array_is_list($owners)) { throw new PolicyUnavailable(); }
			foreach ($owners as $owner) { if (!is_string($owner)) { throw new PolicyUnavailable(); } IdentityKey::user($owner); }
		} catch (Throwable) { throw new PolicyUnavailable('Calendar reminder policy unavailable'); }
		$rules = [];
		foreach ([...$this->series, ...$this->occurrences] as $identity) {
			$base = $identity->baseIdentity();
			if ($base->kind === EventExclusionIdentity::ADMIN_GLOBAL
				|| $base->kind === EventExclusionIdentity::PERSONAL && $base->subjectId === $actor
				|| $base->kind === EventExclusionIdentity::ADMIN_OWNER && in_array($base->subjectId, $owners, true)) { $rules[] = $base; }
		}
		return $rules;
	}

}
