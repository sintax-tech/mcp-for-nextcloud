<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use stdClass;
use Throwable;

/** Strict bounded codec for one shared policy envelope, not a storage backend or a second transaction engine. */
final class EventRuleDocument {
	/** Combined rules and live/expired admission records; no truncation on overflow. */
	public const MAX_ENTRIES = 2000;
	/** Encoded UTF-8 document bytes; keeps paired receipt snapshots bounded too. */
	public const MAX_BYTES = 1048576;
	/** Combined encoded personal rules and live references contributed by one ordinary actor. */
	public const MAX_ACTOR_BYTES = 65536;

	/** @param EventRuleRegistry $registry Closed code bindings; missing occurrence support fails its entire read. */
	public function __construct(private EventRuleRegistry $registry = new EventRuleRegistry()) {}

	/** @param string|null $raw Complete config value; only actual key absence is null.
	 * @return array{rules:list<EventExclusionRule>,admissionRefs:list<EventAdmissionReference>} Complete validated snapshot.
	 * @throws PolicyUnavailable For any bad version, field, family, count, bytes, duplicate or record; no partial list.
	 */
	public function decode(?string $raw): array {
		if ($raw === null) { return ['rules' => [], 'admissionRefs' => []]; }
		try {
			if (strlen($raw) > self::MAX_BYTES) { throw new EventRuleLimit(); }
			$value = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
			self::fields($value, ['v', 'rules', 'admissionRefs']);
			if ($value->v !== 1 || !is_array($value->rules) || !is_array($value->admissionRefs)) { throw new InvalidArgumentException(); }
			self::capacity(count($value->rules) + count($value->admissionRefs));
			$rules = [];
			$refs = [];
			foreach ($value->rules as $row) {
				self::fields($row, property_exists($row, 'pointer') ? ['ruleId', 'family', 'identity', 'createdAt', 'pointer'] : ['ruleId', 'family', 'identity', 'createdAt']);
				if (!is_string($row->ruleId) || !is_string($row->family) || !$row->identity instanceof stdClass || !is_int($row->createdAt)) {
					throw new InvalidArgumentException();
				}
				$pointer = null;
				if (property_exists($row, 'pointer')) {
					self::fields($row->pointer, ['calendarUri', 'objectUri']);
					if (!is_string($row->pointer->calendarUri) || !is_string($row->pointer->objectUri)) { throw new InvalidArgumentException(); }
					$pointer = new PersonalEventPointer($row->pointer->calendarUri, $row->pointer->objectUri);
				}
				$rules[] = new EventExclusionRule($row->ruleId, $this->registry->decode($row->family, $row->identity), $row->createdAt, $pointer);
			}
			foreach ($value->admissionRefs as $row) {
				self::fields($row, ['ref', 'owner', 'identity', 'createdAt']);
				if (!is_string($row->ref) || !is_string($row->owner) || !$row->identity instanceof stdClass || !is_int($row->createdAt)) {
					throw new InvalidArgumentException();
				}
				$refs[] = new EventAdmissionReference($row->ref, $row->owner, $this->registry->decode('occurrence', $row->identity), $row->createdAt);
			}
			self::unique($rules, $refs);
			return ['rules' => $rules, 'admissionRefs' => $refs];
		} catch (Throwable) { throw new PolicyUnavailable('Event exclusion policy unavailable'); }
	}

	/** @param list<EventExclusionRule> $rules Complete desired rule list.
	 * @param list<EventAdmissionReference> $refs Complete desired admission-reference list, with no resurrected consumption.
	 * @return string Fully validated document, to be written only inside the existing policy transaction.
	 * @throws EventRuleLimit Before storage if count/encoded bytes exceed declared capacity.
	 * @throws InvalidArgumentException For invalid or duplicate typed records.
	 */
	public function encode(array $rules, array $refs): string {
		if (!array_is_list($rules) || !array_is_list($refs)) { throw new InvalidArgumentException('Invalid event policy document'); }
		self::capacity(count($rules) + count($refs));
		self::unique($rules, $refs);
		$value = ['v' => 1, 'rules' => [], 'admissionRefs' => []];
		foreach ($rules as $rule) {
			$row = ['ruleId' => $rule->id, 'family' => $rule->identity->family(),
				'identity' => $this->registry->encode($rule->identity), 'createdAt' => $rule->createdAt];
			if ($rule->pointer !== null) { $row['pointer'] = ['calendarUri' => $rule->pointer->calendarUri, 'objectUri' => $rule->pointer->objectUri]; }
			$value['rules'][] = $row;
		}
		foreach ($refs as $ref) {
			$value['admissionRefs'][] = ['ref' => $ref->ref, 'owner' => $ref->owner,
				'identity' => $this->registry->encode($ref->identity), 'createdAt' => $ref->createdAt];
		}
		$raw = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (strlen($raw) > self::MAX_BYTES) { throw new EventRuleLimit(); }
		return $raw;
	}

	/** @param array $rules Complete typed rules after the proposed mutation. @param array $refs Pruned current live references.
	 * @param string $actor Exact contributor. @param string $refusal Uniform owning-command refusal.
	 * @return void @throws InvalidArgumentException When this account's contribution exceeds 64 KiB, before global encoding.
	 */
	public function assertActorCapacity(array $rules, array $refs, string $actor, string $refusal): void {
		$ownRules = array_values(array_filter($rules, static fn ($rule): bool => $rule->identity->baseIdentity()->kind === EventExclusionIdentity::PERSONAL && $rule->identity->baseIdentity()->subjectId === $actor));
		$ownRefs = array_values(array_filter($refs, static fn ($ref): bool => $ref->owner === $actor));
		try { $bytes = strlen($this->encode($ownRules, $ownRefs)); }
		catch (EventRuleLimit) { throw new InvalidArgumentException($refusal); }
		if ($bytes > self::MAX_ACTOR_BYTES) throw new InvalidArgumentException($refusal);
	}

	/** @param mixed $value Candidate JSON object. @param list<string> $expected Exact versioned fields.
	 * @return void @throws InvalidArgumentException When an object has missing or extra fields or wrong container type.
	 */
	private static function fields(mixed $value, array $expected): void {
		if (!$value instanceof stdClass) { throw new InvalidArgumentException(); }
		$actual = array_keys(get_object_vars($value));
		sort($actual);
		sort($expected);
		if ($actual !== $expected) { throw new InvalidArgumentException(); }
	}

	/** @param int $count Combined records. @return void @throws EventRuleLimit Before any native config write. */
	private static function capacity(int $count): void {
		if ($count > self::MAX_ENTRIES) { throw new EventRuleLimit(); }
	}

	/** @param array $rules Typed rule list. @param array $refs Typed reference list.
	 * @return void @throws InvalidArgumentException For wrong values, duplicate rule IDs/identities or duplicate references.
	 */
	private static function unique(array $rules, array $refs): void {
		$ids = $keys = $references = [];
		foreach ($rules as $rule) {
			if (!$rule instanceof EventExclusionRule || isset($ids[$rule->id]) || isset($keys[$rule->identity->key()])) {
				throw new InvalidArgumentException('Invalid or duplicate event rule');
			}
			$ids[$rule->id] = $keys[$rule->identity->key()] = true;
		}
		foreach ($refs as $ref) {
			if (!$ref instanceof EventAdmissionReference || isset($references[$ref->ref])) { throw new InvalidArgumentException('Invalid or duplicate event reference'); }
			$references[$ref->ref] = true;
		}
	}
}
