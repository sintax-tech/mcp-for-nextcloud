<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\MailUnavailableException;

/** Plans a reply without saving or sending anything: the message answered is read, never written. */
final class ReplyMessagePreview {
	/**
	 * @param MailReplySource $source the message answered and its account
	 * @param MailReplyPlan $plans the plan and its state
	 */
	public function __construct(private MailReplySource $source, private MailReplyPlan $plans) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments, without confirm
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> the plan
	 * @throws ArgumentValidationException for a value the user gave that a message cannot carry
	 * @throws ToolFailure when the message cannot be answered, see {@see MailReplySource::read()} and
	 *     {@see MailReplyRecipients::of()}
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function plan(array $arguments, string $userId): array {
		$request = MailReplyRequest::from($arguments);
		$source = $this->source->read($userId, $request->messageId);
		return $this->plans->plan($userId, $source, MailReplyRecipients::of($source['original'], $source['from']['senderAddress'], $request));
	}
}
