<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/** Rule-list mutations only; native selection is admitted before locking and references retain their independent lifecycle. */
final class EventRuleCommands {
	/** Personal rules across series and occurrence families, bounded independently for each actor. */
	public const MAX_PERSONAL_PER_ACTOR = 100;
	/** @param EventRuleTransaction $transaction Existing policy participant. @param EventRuleDocument $document Complete closed registry.
	 * @param ITimeFactory $time Rule creation clock, never event time.
	 */
	public function __construct(private EventRuleTransaction $transaction, private EventRuleDocument $document, private ITimeFactory $time) {}

	/** @param string $expected Required revision. @param string $actor Session actor, revalidated by the service adapter.
	 * @param EventRuleIdentity $identity Series or occurrence with this actor's PERSONAL base, even for an organizer.
	 * @param Closure $admit Fresh native UID/ACL/CLASS selection verification outside the mutex, including duplicate marks.
	 * @param PersonalEventPointer|null $pointer Saved owner-only locator; public mark adapters require the exact selected pointer.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque committed personal result.
	 * @throws InvalidArgumentException For a foreign actor/layer or unavailable selection.
	 */
	public function addPersonal(string $expected, string $actor, EventRuleIdentity $identity, Closure $admit, ?PersonalEventPointer $pointer = null): array {
		$base = $identity->baseIdentity();
		if ($base->kind !== EventExclusionIdentity::PERSONAL || $base->subjectId !== $actor) { throw new InvalidArgumentException('Event rule unavailable'); }
		return $this->add($expected, $actor, $identity, EventRulePayload::PERSONAL_UPDATE, $admit, $pointer);
	}

	/** @param string $expected Required revision. @param string $actor Validated administrator.
	 * @param EventExclusionIdentity $identity Explicit typed administrative series input, never a promoted private mark or occurrence.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque result; no foreign event is read or confirmed to exist.
	 * @throws InvalidArgumentException For personal input; occurrence additions use single-use references instead.
	 */
	public function addAdministrative(string $expected, string $actor, EventExclusionIdentity $identity): array {
		if ($identity->kind === EventExclusionIdentity::PERSONAL) { throw new InvalidArgumentException('Event rule unavailable'); }
		return $this->add($expected, $actor, $identity, EventRulePayload::ADMIN_UPDATE, static fn () => null);
	}

	/** @param string $expected Required revision. @param string $actor Session actor. @param string $id Opaque own mark.
	 * @return array{revision:string,changed:bool,receiptId:?string} Removal without touching another actor or administrative rule.
	 * @throws InvalidArgumentException Uniform missing/foreign/administrative refusal.
	 */
	public function removePersonal(string $expected, string $actor, string $id): array {
		return $this->remove($expected, $actor, $id, false);
	}

	/** @param string $expected Required revision. @param string $actor Validated administrator. @param string $id Opaque entry, including a personal mark.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque result without its private identity or issuer.
	 * @throws InvalidArgumentException Uniform missing entry refusal.
	 */
	public function removeAdministrative(string $expected, string $actor, string $id): array {
		return $this->remove($expected, $actor, $id, true);
	}

	/** @param string $expected Receipt's required revision. @param string $actor Receipt owner. @param string $receiptId Original receipt ID.
	 * @param string $action Original exact update action. @param array{key:string,before:?string,after:?string} $change Validated complete receipt snapshots.
	 * @return array{revision:string,changed:bool,receiptId:?string} Rules restored while current admissionRefs remain untouched.
	 * @throws InvalidArgumentException For an invalid original receipt. @throws PolicyConflict If the persisted state differs.
	 */
	public function restoreChange(string $expected, string $actor, string $receiptId, string $action, array $change): array {
		if (!PolicyEventsMapper::validId($receiptId) || ($change['key'] ?? null) !== EventRuleConfig::KEY) { throw new InvalidArgumentException('Event rule unavailable'); }
		EventRulePayload::receipt($actor, $action, '0', '1', $change['before'], $change['after'], $change['prunedAt'] ?? null);
		$undo = $action === EventRulePayload::PERSONAL_UPDATE ? EventRulePayload::PERSONAL_UNDO : EventRulePayload::ADMIN_UNDO;
		return $this->transaction->commit($expected, $actor, static fn () => null, function (?string $raw, string $commandId, mixed $prepared, ?string $original) use ($change, $undo): EventRuleChange {
			if ($original !== $change['after']) { throw new PolicyConflict(); }
			$before = $this->document->decode($change['before']);
			$current = $this->document->decode($raw);
			$restored = $change['before'] === null && $before['rules'] === [] && $current['admissionRefs'] === []
				? null : $this->document->encode($before['rules'], $current['admissionRefs']);
			return new EventRuleChange($undo, $restored);
		}, $receiptId);
	}

	/** @param string $expected Revision. @param string $actor Actor. @param EventRuleIdentity $identity Admitted identity.
	 * @param string $action Exact layer update. @param Closure $prepare Native work before locking.
	 * @param PersonalEventPointer|null $pointer Personal metadata, never part of the exclusion key.
	 * @return array Opaque result after one complete document encoding.
	 */
	private function add(string $expected, string $actor, EventRuleIdentity $identity, string $action, Closure $prepare, ?PersonalEventPointer $pointer = null): array {
		return $this->transaction->commit($expected, $actor, $prepare, function (?string $raw, string $commandId) use ($identity, $action, $pointer): EventRuleChange {
			$value = $this->document->decode($raw);
			foreach ($value['rules'] as $rule) { if ($rule->identity->key() === $identity->key()) { return new EventRuleChange($action, $raw); } }
			$base = $identity->baseIdentity();
			if ($base->kind === EventExclusionIdentity::PERSONAL) {
				$count = count(array_filter($value['rules'], static fn ($rule): bool => $rule->identity->baseIdentity()->kind === EventExclusionIdentity::PERSONAL && $rule->identity->baseIdentity()->subjectId === $base->subjectId));
				if ($count >= self::MAX_PERSONAL_PER_ACTOR) throw new InvalidArgumentException('Event rule unavailable');
			}
			$value['rules'][] = new EventExclusionRule($commandId, $identity, $this->time->getTime(), $pointer);
			if ($base->kind === EventExclusionIdentity::PERSONAL) $this->document->assertActorCapacity($value['rules'], $value['admissionRefs'], $base->subjectId, 'Event rule unavailable');
			return new EventRuleChange($action, $this->document->encode($value['rules'], $value['admissionRefs']));
		});
	}

	/** @param string $expected Revision. @param string $actor Authenticated owner/admin. @param string $id Opaque rule ID.
	 * @param bool $admin The service already validated administrative access.
	 * @return array Opaque mutation; removing an orphan does not require native event content.
	 */
	private function remove(string $expected, string $actor, string $id, bool $admin): array {
		return $this->transaction->commit($expected, $actor, static fn () => null, function (?string $raw) use ($actor, $id, $admin): EventRuleChange {
			$value = $this->document->decode($raw);
			foreach ($value['rules'] as $index => $rule) {
				if ($rule->id !== $id) { continue; }
				$base = $rule->identity->baseIdentity();
				if (!$admin && ($base->kind !== EventExclusionIdentity::PERSONAL || $base->subjectId !== $actor)) { break; }
				unset($value['rules'][$index]);
				return new EventRuleChange($admin ? EventRulePayload::ADMIN_UPDATE : EventRulePayload::PERSONAL_UPDATE,
					$this->document->encode(array_values($value['rules']), $value['admissionRefs']));
			}
			throw new InvalidArgumentException('Event rule unavailable');
		});
	}
}
