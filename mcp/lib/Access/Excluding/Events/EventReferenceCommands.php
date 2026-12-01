<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCP\AppFramework\Utility\ITimeFactory;

/** Intentional occurrence admissions: issue/revoke privately, then atomically consume once with the administrative rule. */
final class EventReferenceCommands {
	/** Per-owner live admissions, well below the shared 2000-record envelope. */
	public const MAX_LIVE_PER_OWNER = 50;
	/** @param EventRuleTransaction $transaction Shared policy participant. @param EventRuleDocument $document Complete closed registry.
	 * @param ITimeFactory $time Issuance/expiration clock, using the existing receipt TTL.
	 */
	public function __construct(private EventRuleTransaction $transaction, private EventRuleDocument $document, private ITimeFactory $time) {}

	/** @param string $expected Required revision. @param string $actor Session issuer, revalidated by the service.
	 * @param EventRuleSelection $selection Exact native object and original occurrence selection.
	 * @param OccurrenceNativeAdmission $admission Native-only classification/ACL outside the mutex, never a personal-mark lookup.
	 * @return array{revision:string,reference:string,expiresAt:int} Deliberate admission reference, never an undo receipt.
	 * @throws InvalidArgumentException For an unavailable selection; no native content is disclosed by failure.
	 */
	public function issue(string $expected, string $actor, EventRuleSelection $selection, OccurrenceNativeAdmission $admission): array {
		$issued = null;
		$result = $this->transaction->commit($expected, $actor, static fn () => $admission->admit($actor, $selection),
			function (?string $raw, string $commandId, EventRuleIdentity $identity) use ($actor, &$issued): EventRuleChange {
				$value = $this->document->decode($raw);
				$count = 0;
				foreach ($value['admissionRefs'] as $ref) {
					if ($ref->owner !== $actor) continue;
					++$count;
					if ($ref->createdAt <= $this->time->getTime() && $ref->identity->key() === $identity->key()) { $issued = $ref; return new EventRuleChange(EventRulePayload::REF_ISSUE, $raw); }
				}
				if ($count >= self::MAX_LIVE_PER_OWNER) throw new InvalidArgumentException('Event reference unavailable');
				$issued = new EventAdmissionReference('event-admission:' . $commandId, $actor, $identity, $this->time->getTime());
				$value['admissionRefs'][] = $issued;
				$this->document->assertActorCapacity($value['rules'], $value['admissionRefs'], $actor, 'Event reference unavailable');
				return new EventRuleChange(EventRulePayload::REF_ISSUE, $this->document->encode($value['rules'], $value['admissionRefs']));
			});
		return ['revision' => $result['revision'], 'reference' => $issued->ref, 'expiresAt' => $issued->createdAt + ReceiptRestorer::RECEIPT_TTL];
	}

	/** @param string $expected Required revision. @param string $actor Session issuer. @param string $reference Opaque admission token.
	 * @return array{revision:string,changed:bool} No undo; a revoked admission stays absent.
	 * @throws InvalidArgumentException Uniform missing/expired/future/consumed/foreign reference refusal.
	 */
	public function revoke(string $expected, string $actor, string $reference): array {
		$result = $this->transaction->commit($expected, $actor, static fn () => null, function (?string $raw) use ($actor, $reference): EventRuleChange {
			$value = $this->document->decode($raw);
			foreach ($value['admissionRefs'] as $index => $ref) {
				if ($ref->ref !== $reference || $ref->owner !== $actor) { continue; }
				$now = $this->time->getTime();
				if ($now < $ref->createdAt || $now >= $ref->createdAt + ReceiptRestorer::RECEIPT_TTL) { break; }
				unset($value['admissionRefs'][$index]);
				return new EventRuleChange(EventRulePayload::REF_REVOKE, $this->document->encode($value['rules'], array_values($value['admissionRefs'])));
			}
			throw new InvalidArgumentException('Event reference unavailable');
		});
		return ['revision' => $result['revision'], 'changed' => $result['changed']];
	}

	/** @param string $expected Required revision. @param string $actor Validated administrator. @param string $reference Owner-provided opaque token.
	 * @return array{revision:string,changed:bool,receiptId:?string} Only commit metadata; no issuer, UID, RID or native owner.
	 * @throws InvalidArgumentException Identical unknown/expired/consumed refusal; duplicate rule still consumes the reference.
	 */
	public function consume(string $expected, string $actor, string $reference): array {
		return $this->transaction->commit($expected, $actor, static fn () => null, function (?string $raw, string $commandId) use ($reference): EventRuleChange {
			$value = $this->document->decode($raw);
			foreach ($value['admissionRefs'] as $index => $ref) {
				if ($ref->ref !== $reference) { continue; }
				$now = $this->time->getTime();
				if ($now < $ref->createdAt || $now >= $ref->createdAt + ReceiptRestorer::RECEIPT_TTL) { break; }
				unset($value['admissionRefs'][$index]);
				$action = EventRulePayload::REF_CONSUME;
				$exists = false;
				foreach ($value['rules'] as $rule) { if ($rule->identity->key() === $ref->identity->key()) { $exists = true; break; } }
				if (!$exists) {
					$value['rules'][] = new EventExclusionRule($commandId, $ref->identity, $now);
					$action = EventRulePayload::ADMIN_UPDATE;
				}
				return new EventRuleChange($action, $this->document->encode($value['rules'], array_values($value['admissionRefs'])));
			}
			throw new InvalidArgumentException('Event reference unavailable');
		});
	}
}
