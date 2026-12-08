<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Integration\MailSendOutbox;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Modules\Mail\Sending\MailSendOutcome;

/**
 * The confirmed mail_reply_message: everything the plan showed is read again ({@see MailReplySource}), the reply is
 * worked out again and compared with the plan_state the user confirmed, and any difference answers the new plan
 * without sending. Then the Mail app saves and sends it once through its Outbox and send chain, with the Message-ID of
 * the message answered ({@see MailSendOutbox}): the Mail app sets In-Reply-To and References and flags the message
 * answered. The answer says what the recorded status means ({@see MailSendOutcome}). Nothing is retried: an uncertain
 * send is reported as such, and the Mail app never sends again a message whose earlier send was unclear.
 */
final class ReplyMessageHandler {
	/**
	 * @param MailReplySource $source the message answered and its account, read again
	 * @param MailReplyPlan $plans the plan and its state
	 * @param MailSendOutbox $outbox saves and sends through the Mail app
	 * @param MailServices $services resolver of the Mail classes, for the status values
	 */
	public function __construct(
		private MailReplySource $source,
		private MailReplyPlan $plans,
		private MailSendOutbox $outbox,
		private MailServices $services,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments with confirm and plan_state
	 * @param string $userId authenticated user UID
	 * @return array{content: list<array{type: string, text: string}>} MCP result
	 * @throws ArgumentValidationException when plan_state is missing, or for a value the user gave that a message cannot
	 *     carry
	 * @throws PlanChanged when the message answered, its account or the reply are not the approved ones: nothing is sent
	 * @throws ToolFailure when the message cannot be answered, the save failed (not sent) or the send failed (outcome
	 *     unknown)
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function handle(array $arguments, string $userId): array {
		PlanState::require($arguments);
		$request = MailReplyRequest::from($arguments);
		$source = $this->source->read($userId, $request->messageId);
		$reply = MailReplyRecipients::of($source['original'], $source['from']['senderAddress'], $request);
		if (!PlanState::matches($this->plans->state($userId, $source, $reply), $arguments)) {
			throw new PlanChanged($this->plans->plan($userId, $source, $reply, true));
		}
		$statuses = $this->services->localMessageStatuses($userId, MailSendOutcome::STATUSES);
		$result = $this->outbox->send($userId, $source['from']['account'], $reply, $source['inReplyTo']);
		return ToolResult::json(['accountId' => (int)$source['from']['account']->getId(), 'answeredMessageId' => (int)$source['found']['message']->getId()]
			+ MailSendOutcome::of($result, $statuses));
	}
}
