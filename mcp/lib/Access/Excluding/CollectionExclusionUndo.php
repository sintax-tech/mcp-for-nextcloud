<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable, ReceiptExpired, ReceiptNotFound};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;
use UnexpectedValueException;

/** Loads only an administrator's own exclusion receipt before restoring its exact raw presence state. */
final class CollectionExclusionUndo {
	/** @param PolicyEventsMapper $events Shared transactional outbox storage.
	 * @param ITimeFactory $time Official clock. @param CollectionExclusionCommands $commands Participant in the same engine.
	 */
	public function __construct(private PolicyEventsMapper $events, private ITimeFactory $time, private CollectionExclusionCommands $commands) {}

	/** @param string $id Candidate receipt ID. @return bool Dispatch hint only; never authorizes a restoration.
	 * @throws PolicyUnavailable When the event cannot be safely read.
	 */
	public function recognizes(string $id): bool {
		$event = $this->event($id);
		return $event !== null && $event['kind'] === PolicyEventsMapper::KIND_RECEIPT
			&& ($event['payload']['action'] ?? null) === CollectionExclusionReceipt::UPDATE;
	}

	/** @param string $id Receipt ID. @param string $expected Exact required policy revision. @param string $actor Owning administrator.
	 * @return array{revision:string,changed:int} Durable restoration with no new receipt.
	 * @throws ReceiptNotFound|ReceiptExpired|PolicyConflict|PolicyUnavailable On ownership, expiry, CAS or storage failure.
	 */
	public function restore(string $id, string $expected, string $actor): array {
		DecimalCounter::validate($expected);
		$payload = $this->load($id, $actor, true);
		if ($payload['revision'] !== $expected) { throw new PolicyConflict(); }
		$result = $this->commands->restoreChange($expected, $actor, $id, $payload['changes'][0]);
		return ['revision' => $result['revision'], 'changed' => (int)$result['changed']];
	}

	/** @param string $id Candidate ID. @param string $actor Administrator UID.
	 * @return list<string>|null No user subjects for a valid own receipt; null if unknown, foreign or unavailable.
	 */
	public function users(string $id, string $actor): ?array {
		try { $this->load($id, $actor, false); return []; }
		catch (ReceiptNotFound|PolicyUnavailable) { return null; }
	}

	/** @param string $id Candidate ID. @param string $actor Owning administrator. @param bool $live Require unexpired receipt.
	 * @return array Validated own payload.
	 * @throws ReceiptNotFound|ReceiptExpired|PolicyUnavailable When ownership, expiry or storage cannot be admitted.
	 */
	private function load(string $id, string $actor, bool $live): array {
		$event = $this->event($id);
		if ($event === null || $event['kind'] !== PolicyEventsMapper::KIND_RECEIPT || ($event['payload']['actor'] ?? null) !== $actor) {
			throw new ReceiptNotFound();
		}
		try { $payload = CollectionExclusionReceipt::validate(PolicyEventsMapper::KIND_RECEIPT, $event['payload']); }
		catch (UnexpectedValueException) { throw new PolicyUnavailable('Invalid stored collection receipt'); }
		if ($live && $this->time->getTime() >= $event['createdAt'] + ReceiptRestorer::RECEIPT_TTL) { throw new ReceiptExpired(); }
		return $payload;
	}

	/** @param string $id Candidate receipt ID. @return array|null Stored event, or null for invalid/unknown IDs.
	 * @throws PolicyUnavailable On corrupt event data or unavailable storage.
	 */
	private function event(string $id): ?array {
		if (!PolicyEventsMapper::validId($id)) { return null; }
		try { return $this->events->find($id); }
		catch (Throwable) { throw new PolicyUnavailable('Cannot read collection exclusion receipt'); }
	}
}
