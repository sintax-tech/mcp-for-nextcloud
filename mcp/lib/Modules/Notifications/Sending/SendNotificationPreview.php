<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use InvalidArgumentException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;

/** The inert plan of notifications_send: who receives it (always the actor) and exactly what it will say. */
final class SendNotificationPreview {
	/**
	 * @param SendNotificationInput $input validated subject, message and link
	 * @param SendAdmission $admission app, session and grant checks
	 */
	public function __construct(private SendNotificationInput $input, private SendAdmission $admission) {
	}

	/**
	 * @param string $actor authenticated account, the only recipient
	 * @param array<string,mixed> $arguments submitted arguments
	 * @return array<string,mixed> plan, or a tool error when the arguments are refused
	 * @throws ToolFailure when the app is unavailable or the session or the grant refuses
	 */
	public function describe(string $actor, array $arguments): array {
		$this->admission->admit($actor);
		try {
			$draft = $this->input->draft($arguments);
		} catch (InvalidArgumentException $refusal) {
			return ToolResult::error($refusal->getMessage());
		}
		// 'message' is the sentence every plan ends with; the text of the notification travels as 'body'.
		return ['recipient' => $actor, 'from' => 'MCP for Cloud', 'subject' => $draft->subject, 'body' => $draft->message,
			'link' => $draft->link, 'message' => SendingMessages::planMessage(), 'warning' => SendingMessages::planWarning()];
	}
}
