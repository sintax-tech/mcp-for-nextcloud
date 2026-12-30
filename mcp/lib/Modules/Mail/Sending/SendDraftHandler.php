<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Sending;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Mail\Integration\MailDraftDelivery;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailSendMessages;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** Rechecks confirmation under a per-draft lock before asking the native Mail service to send once. */
final class SendDraftHandler {
	/**
	 * @param SendDraftPlan $plans Rechecks scope and the exact draft state.
	 * @param MailDraftDelivery $delivery Stages and sends through the native Outbox.
	 * @param ILockingProvider $locks Serializes concurrent MCP sends of the same draft.
	 */
	public function __construct(
		private SendDraftPlan $plans,
		private MailDraftDelivery $delivery,
		private ILockingProvider $locks,
	) {}

	/**
	 * @param array<string,mixed> $arguments Validated confirmation with the original plan state.
	 * @param string $userId Authenticated actor.
	 * @return array<string,mixed> Native send outcome.
	 * @throws PlanChanged When a fresh plan is required.
	 * @throws ToolFailure When the draft is inaccessible, locked or could not be sent.
	 */
	public function handle(array $arguments, string $userId): array {
		PlanState::require($arguments);
		$id = SendDraftId::from($arguments);
		// Keep the complete lock identity inside the native 64-character key.
		$key = hash('sha256', 'mcp/mail/send-draft/' . $userId . '/' . $id);
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $failure) {
			throw new ToolFailure(MailSendDraftMessages::busy(), 0, $failure);
		}
		try {
			if (!$this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new ToolFailure(MailSendDraftMessages::busy());
			}
			$draft = $this->plans->resolve($userId, $id);
			if (!PlanState::matches($draft['plan'][PlanState::ARGUMENT], $arguments)) {
				throw new PlanChanged($draft['plan'] + ['warnings' => [['message' => MailSendMessages::planChanged()]]]);
			}
			return ToolResult::json($this->delivery->deliver($userId, $id, $draft['account'], $draft['message'], $draft['html'], $draft['plainAlternative'], $draft['attachments'], $draft['parent']));
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
