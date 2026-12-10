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
use OCA\Mcp\Modules\Notifications\Integration\NotificationsDelivery;

/** The confirmed notifications_send: validates and admits again, sends once to the actor and answers the read-back. */
final class SendNotificationHandler {
	/**
	 * @param SendNotificationInput $input validated subject, message and link
	 * @param SendAdmission $admission app, session and grant checks
	 * @param NotificationsDelivery $delivery native send and read-back
	 */
	public function __construct(
		private SendNotificationInput $input,
		private SendAdmission $admission,
		private NotificationsDelivery $delivery,
	) {
	}

	/**
	 * @param string $actor authenticated account, the only recipient
	 * @param array<string,mixed> $arguments submitted arguments with confirm
	 * @return array<string,mixed> receipt, or a tool error when the arguments are refused
	 * @throws ToolFailure when the app is unavailable or the session or the grant refuses
	 */
	public function apply(string $actor, array $arguments): array {
		$this->admission->admit($actor);
		try {
			$draft = $this->input->draft($arguments);
		} catch (InvalidArgumentException $refusal) {
			return ToolResult::error($refusal->getMessage());
		}
		return ToolResult::json($this->delivery->send($actor, $draft));
	}
}
