<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Facade\FacadeReceipts;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;
use UnexpectedValueException;

/** Actor/layer-bound receipt loading; CAS makes reuse impossible and restoration never resurrects admission references. */
final class EventRuleUndo {
	/** @param PolicyEventsMapper $events Existing shared outbox. @param ITimeFactory $time Same receipt TTL clock.
	 * @param EventRuleCommands $commands Rule-only restoration through the existing policy engine.
	 */
	public function __construct(private PolicyEventsMapper $events, private ITimeFactory $time, private EventRuleCommands $commands) {}

	/** @param string $id Opaque original receipt. @param string $expected Required receipt revision.
	 * @param string $actor Current actor, authenticated again by the service. @param bool $administrative Administrative service, never client-selected privilege.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque result; no new undo receipt or private snapshot.
	 * @throws InvalidArgumentException Same refusal for missing/foreign/wrong-layer/expired/reused receipts.
	 * @throws PolicyUnavailable Indeterminate storage or malformed own stored receipt, sanitized without an exception chain.
	 */
	public function restore(string $id, string $expected, string $actor, bool $administrative): array {
		try {
			$payload = $this->load($id, $actor, $administrative);
			if ($payload['revision'] !== $expected) { throw new InvalidArgumentException(); }
			return $this->commands->restoreChange($expected, $actor, $id, $payload['action'], $payload['changes'][0]);
		} catch (InvalidArgumentException|PolicyConflict) { throw new InvalidArgumentException(FacadeReceipts::UNAVAILABLE); }
	}

	/** @param string $id Candidate receipt ID. @param string $actor Authenticated receipt owner.
	 * @param bool $admin Exact administrative layer, selected by the authorized adapter.
	 * @return array Complete internal validated live receipt.
	 * @throws InvalidArgumentException Generic ownership/lifetime/layer refusal. @throws PolicyUnavailable Corrupt storage.
	 */
	private function load(string $id, string $actor, bool $admin): array {
		if (!PolicyEventsMapper::validId($id)) { throw new InvalidArgumentException(); }
		try { $event = $this->events->find($id); }
		catch (Throwable) { throw new PolicyUnavailable('Event receipt storage unavailable'); }
		$action = $admin ? EventRulePayload::ADMIN_UPDATE : EventRulePayload::PERSONAL_UPDATE;
		if ($event === null || $event['kind'] !== PolicyEventsMapper::KIND_RECEIPT
			|| ($event['payload']['actor'] ?? null) !== $actor || ($event['payload']['action'] ?? null) !== $action) {
			throw new InvalidArgumentException();
		}
		try { $payload = EventRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $event['payload']); }
		catch (UnexpectedValueException) { throw new PolicyUnavailable('Event receipt storage unavailable'); }
		$now = $this->time->getTime();
		if ($now < $event['createdAt'] || $now >= $event['createdAt'] + ReceiptRestorer::RECEIPT_TTL) { throw new InvalidArgumentException(); }
		return $payload;
	}
}
