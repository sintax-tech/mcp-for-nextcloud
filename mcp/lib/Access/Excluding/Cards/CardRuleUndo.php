<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Facade\FacadeReceipts;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable};
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;
use UnexpectedValueException;

/** Actor/layer-bound receipt loading; CAS makes reuse impossible and restoration never writes native card data. */
final class CardRuleUndo implements CardProtectionUndo {
	/** @param PolicyEventsMapper $events Existing shared outbox. @param ITimeFactory $time Same receipt TTL clock.
	 * @param CardRuleCommands $commands Rule-only restoration through the existing policy engine.
	 */
	public function __construct(private PolicyEventsMapper $events, private ITimeFactory $time, private CardRuleCommands $commands) {}

	/** @inheritDoc */
	public function personal(string $actorId, string $receiptId): array {
		return $this->restore($receiptId, $actorId, false);
	}

	/** @inheritDoc */
	public function administrative(string $adminId, string $receiptId): array {
		return $this->restore($receiptId, $adminId, true);
	}

	/** @param string $id Original opaque receipt. @param string $actor Current revalidated session owner.
	 * @param bool $administrative Exact layer selected by the authorized facade.
	 * @return array Opaque result; CAS uses only the stored receipt revision.
	 * @throws InvalidArgumentException Identical foreign/expired/reused/moved-revision refusal. @throws PolicyUnavailable Indeterminate storage.
	 */
	private function restore(string $id, string $actor, bool $administrative): array {
		try {
			$payload = $this->load($id, $actor, $administrative);
			return $this->commands->restoreChange($payload['revision'], $actor, $id, $payload['action'], $payload['changes'][0]);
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
		catch (Throwable) { throw new PolicyUnavailable('Card receipt storage unavailable'); }
		$action = $admin ? CardProtectionCommands::ADMIN_UPDATE : CardProtectionCommands::PERSONAL_UPDATE;
		if ($event === null || $event['kind'] !== PolicyEventsMapper::KIND_RECEIPT
			|| ($event['payload']['actor'] ?? null) !== $actor || ($event['payload']['action'] ?? null) !== $action) {
			throw new InvalidArgumentException();
		}
		try { $payload = CardRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $event['payload']); }
		catch (UnexpectedValueException) { throw new PolicyUnavailable('Card receipt storage unavailable'); }
		$now = $this->time->getTime();
		if ($now < $event['createdAt'] || $now >= $event['createdAt'] + ReceiptRestorer::RECEIPT_TTL) { throw new InvalidArgumentException(); }
		return $payload;
	}
}
