<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\OccurrenceAdmissionReferences;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserSession;
use Throwable;

/** Enabled owner's reference facade; all snapshots and effects belong to the existing Calendar policy participant. */
final class PersonalOccurrenceReferences implements OccurrenceAdmissionReferences {
	private const PAGE_SIZE = 50;

	/** @param EventReferenceCommands $commands Existing atomic reference commands, including strict lifetime/ownership checks.
	 * @param EventRuleTransaction $transaction Existing policy snapshot participant; no independent mutex or store.
	 * @param EventRuleDocument $document Complete closed Calendar document, including every other family.
	 * @param OccurrenceNativeAdmission $admission Fresh native ACL/CLASS/UID/RID classification before the policy mutex.
	 * @param IUserSession $session Enabled current actor, never inferred from request parameters.
	 * @param ITimeFactory $time Shared native clock and receipt TTL.
	 */
	public function __construct(private EventReferenceCommands $commands, private EventRuleTransaction $transaction,
		private EventRuleDocument $document, private OccurrenceNativeAdmission $admission, private IUserSession $session,
		private ITimeFactory $time) {}

	/** {@inheritDoc} */
	public function issue(string $actorId, string $expectedRevision, PersonalOccurrenceSelection $selection): array {
		$this->assertActor($actorId);
		return $this->commands->issue($expectedRevision, $actorId, $selection, $this->admission);
	}

	/** {@inheritDoc} */
	public function revoke(string $actorId, string $expectedRevision, string $reference): array {
		$this->assertActor($actorId);
		return $this->commands->revoke($expectedRevision, $actorId, $reference);
	}

	/** {@inheritDoc} */
	public function list(string $actorId, int $page = 1): array {
		$this->assertActor($actorId);
		if ($page < 1 || $page > 10000) throw new InvalidArgumentException('Event references unavailable');
		try {
			$snapshot = $this->transaction->snapshot();
			$value = $this->document->decode($snapshot['raw']);
			$now = $this->time->getTime();
			$refs = array_values(array_filter($value['admissionRefs'], static fn (EventAdmissionReference $ref): bool => $ref->owner === $actorId
				&& $now >= $ref->createdAt && $now < $ref->createdAt + ReceiptRestorer::RECEIPT_TTL));
			usort($refs, static fn (EventAdmissionReference $a, EventAdmissionReference $b): int => ($b->createdAt <=> $a->createdAt) ?: strcmp($a->ref, $b->ref));
			$offset = ($page - 1) * self::PAGE_SIZE;
			$items = [];
			foreach (array_slice($refs, $offset, self::PAGE_SIZE) as $ref) {
				if (!$ref->identity instanceof OccurrenceExclusionIdentity) throw new PolicyUnavailable();
				$items[] = ['reference' => $ref->ref, 'uid' => $ref->identity->event->uid, 'rid' => $ref->identity->rid->key(),
					'createdAt' => $ref->createdAt, 'expiresAt' => $ref->createdAt + ReceiptRestorer::RECEIPT_TTL];
			}
			return ['revision' => $snapshot['revision'], 'items' => $items, 'page' => $page, 'pageSize' => self::PAGE_SIZE,
				'hasMore' => count($refs) > $offset + self::PAGE_SIZE];
		} catch (Throwable) { throw new PolicyUnavailable('Event references unavailable'); }
	}

	/** @param string $actorId Actor supplied by the owner controller. @return void
	 * @throws InvalidArgumentException Any absent, disabled or foreign session before policy or native access.
	 */
	private function assertActor(string $actorId): void {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$user->isEnabled() || $user->getUID() !== $actorId) throw new InvalidArgumentException();
		} catch (Throwable) { throw new InvalidArgumentException('Event references unavailable'); }
	}
}
