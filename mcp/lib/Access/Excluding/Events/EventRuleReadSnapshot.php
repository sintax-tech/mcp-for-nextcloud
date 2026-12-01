<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\{IdentityKey, PolicyStateMapper};
use Throwable;

/** Complete local projection inside the facade's existing mutex; no engine, native lookup or independent pagination. */
final class EventRuleReadSnapshot {
	/** @param EventRuleConfig $config Official config on the common connection. @param EventRuleDocument $document Complete closed registry.
	 * @param PolicyStateMapper $state Same mutex/revision singleton used by the owning facade.
	 */
	public function __construct(private EventRuleConfig $config, private EventRuleDocument $document, private PolicyStateMapper $state) {}

	/** Caller owns the existing policy mutex; native facts were prepared before entering it.
	 * @param string $family Public provider family 'event' or 'occurrence'. @param string $actorId Enabled session actor, revalidated by the facade.
	 * @param list<PersonalMarkTarget> $targets At most fifty exact selected personal targets of this family.
	 * @param array<string,EventRuleNativeContext> $contexts Exact target keys with natively prepared facts; none from HTTP input.
	 * @return array{revision:string,entries:array,marks:array,status:array} Whole-family projections for common global ordering/pagination.
	 * @throws InvalidArgumentException Missing selection, wrong family/actor or malformed request before policy read.
	 * @throws PolicyUnavailable Missing/divergent native facts or any bad complete policy read, never partial/false status.
	 */
	public function snapshot(string $family, string $actorId, array $targets, array $contexts = []): array {
		$this->validateTargets($family, $actorId, $targets, $contexts);
		try {
			$value = $this->document->decode($this->config->read());
			$revision = $this->state->state()['revision'];
			$entries = $marks = $marked = $seriesAdmin = $occurrenceAdmin = [];
			foreach ($value['rules'] as $rule) {
				$identity = $rule->identity;
				$base = $identity->baseIdentity();
				$personal = $base->kind === EventExclusionIdentity::PERSONAL;
				if (!$personal) {
					if ($identity instanceof EventExclusionIdentity) { $seriesAdmin[] = $identity; }
					elseif ($identity instanceof OccurrenceExclusionIdentity) { $occurrenceAdmin[] = $identity; }
				}
				if ($personal && $base->subjectId === $actorId) { $marked[$identity->key()] = true; }
				if (($family === 'event' ? 'series' : 'occurrence') !== $identity->family()) { continue; }
				$entries[] = $identity instanceof OccurrenceExclusionIdentity
					? OccurrenceExclusionProjection::administrative($rule->id, $identity, $rule->createdAt)
					: EventExclusionProjection::administrative($rule->id, $base, $rule->createdAt);
				if (!$personal || $base->subjectId !== $actorId) { continue; }
				$mark = ['id' => $rule->id, 'kind' => $family, 'createdAt' => $rule->createdAt, 'uid' => $base->uid, 'pointer' => $rule->pointer];
				if ($identity instanceof OccurrenceExclusionIdentity) { $mark['rid'] = $identity->rid->key(); }
				$marks[] = $mark;
			}
			$status = [];
			foreach ($targets as $target) {
				$key = $target->key();
				$context = $contexts[$key];
				$protected = (new EventExclusionMatcher())->excludes($seriesAdmin, $actorId, $context->ownerId, $context->uid);
				if ($context->rid !== null) {
					$protected = $protected || (new OccurrenceExclusionMatcher())->excludes($occurrenceAdmin, $actorId, $context->ownerId, $context->uid, $context->rid);
				}
				$status[$key] = ['markedByYou' => isset($marked[$key]), 'protectedByAdministrator' => $protected];
			}
			return ['revision' => $revision, 'entries' => $entries, 'marks' => $marks, 'status' => $status];
		} catch (Throwable) { throw new PolicyUnavailable('Event protection snapshot unavailable'); }
	}

	/** @param string $family Closed provider family. @param string $actorId Current actor. @param array $targets Selected values.
	 * @param array $contexts Native facts prepared outside this mutex.
	 * @return void @throws InvalidArgumentException Bad request. @throws PolicyUnavailable Missing/divergent facts.
	 */
	private function validateTargets(string $family, string $actorId, array $targets, array $contexts): void {
		try {
			IdentityKey::user($actorId);
			if (!in_array($family, ['event', 'occurrence'], true) || !array_is_list($targets) || count($targets) > 50) { throw new InvalidArgumentException(); }
			$keys = [];
			foreach ($targets as $target) {
				if (!$target instanceof PersonalMarkTarget || $target->kind !== $family || $target->selection === null) { throw new InvalidArgumentException(); }
				$base = $target->event ?? $target->occurrence?->event;
				if ($base === null || $base->subjectId !== $actorId || isset($keys[$target->key()])) { throw new InvalidArgumentException(); }
				$keys[$target->key()] = true;
			}
		} catch (Throwable) { throw new InvalidArgumentException('Event status unavailable'); }
		if (count($contexts) !== count($keys) || array_diff_key($contexts, $keys) !== []) { throw new PolicyUnavailable('Event status context unavailable'); }
		foreach ($contexts as $key => $context) {
			if (!$context instanceof EventRuleNativeContext || $context->actorId !== $actorId || $context->key() !== $key) {
				throw new PolicyUnavailable('Event status context unavailable');
			}
		}
	}
}
