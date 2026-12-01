<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable, ReceiptExpired, ReceiptNotFound};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCP\AppFramework\Utility\ITimeFactory;

/** Loads group receipts for their own administrator; never interprets a GID as a receipt user. */
final class GroupScopeReceipts {
	/** @param PolicyEventsMapper $events Shared policy event storage.
	 * @param ITimeFactory $time Official clock.
	 * @param GroupScopeWriter $writer Group participant in the same transaction engine.
	 */
	public function __construct(private PolicyEventsMapper $events, private ITimeFactory $time, private GroupScopeWriter $writer) {}

	/**
	 * Identifies only the payload family for dispatch, without authorizing its use.
	 * @param string $id Candidate event ID.
	 * @return bool Whether the stored receipt declares the group scope action.
	 * @throws PolicyUnavailable On a storage failure.
	 */
	public function recognizes(string $id): bool {
		$event = $this->event($id);
		return $event !== null && $event['kind'] === PolicyEventsMapper::KIND_RECEIPT && ($event['payload']['action'] ?? null) === GroupScopePayload::UPDATE;
	}

	/**
	 * @param string $id Own receipt event ID.
	 * @param string $expectedRevision Exact current revision, also named by the receipt.
	 * @param string $actor Administrator UID; a different actor receives the unknown-receipt response.
	 * @return array{revision:string,changed:int} One or zero group families restored.
	 * @throws ReceiptNotFound|ReceiptExpired|PolicyConflict|PolicyUnavailable On ownership, expiry, revision or read failure.
	 */
	public function restore(string $id, string $expectedRevision, string $actor): array {
		DecimalCounter::validate($expectedRevision);
		$payload = $this->load($id, $actor, true);
		if ($payload['revision'] !== $expectedRevision) { throw new PolicyConflict(); }
		$result = $this->writer->restoreChange($expectedRevision, $actor, $id, $payload['changes'][0]);
		return ['revision' => $result['revision'], 'changed' => (int)$result['changed']];
	}

	/** @param string $id Candidate receipt. @param string $actor Administrator UID.
	 * @return list<string>|null No user subjects for an own group receipt; null for an unknown or foreign one.
	 */
	public function users(string $id, string $actor): ?array {
		try { $this->load($id, $actor, false); return []; }
		catch (ReceiptNotFound|PolicyUnavailable) { return null; }
	}

	/** @param string $id Candidate receipt. @param string $actor Administrator UID. @param bool $live Check expiry.
	 * @return array<string,mixed> Valid group receipt belonging to the actor.
	 * @throws ReceiptNotFound|ReceiptExpired|PolicyUnavailable On ownership, expiry or invalid storage.
	 */
	private function load(string $id, string $actor, bool $live): array {
		$event = $this->event($id);
		if ($event === null || $event['kind'] !== PolicyEventsMapper::KIND_RECEIPT || ($event['payload']['actor'] ?? null) !== $actor) {
			throw new ReceiptNotFound();
		}
		try { $payload = GroupScopePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $event['payload']); }
		catch (\UnexpectedValueException $e) { throw new PolicyUnavailable('Invalid stored group receipt', previous: $e); }
		if ($live && $this->time->getTime() >= $event['createdAt'] + ReceiptRestorer::RECEIPT_TTL) { throw new ReceiptExpired(); }
		return $payload;
	}

	/** @param string $id Candidate event ID. @return array|null Stored event, or null for an invalid/unknown ID.
	 * @throws PolicyUnavailable On corrupt event data or storage failure.
	 */
	private function event(string $id): ?array {
		try { return $this->events->find($id); }
		catch (\Throwable $e) { throw new PolicyUnavailable('Cannot read group scope receipt', previous: $e); }
	}
}
