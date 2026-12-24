<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Notifications\Presentation\NotificationsSchema;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationHandler;

/** Publishes notifications_send: one native notification to the authenticated user only, sent on the authorized call. */
final class SendNotification implements Tool {
	/**
	 * @param SendNotificationHandler $effect the send
	 */
	public function __construct(private SendNotificationHandler $effect) {
	}

	/** @return ToolDefinition subject, optional message and link; no recipient, no confirm */
	public static function definition(): ToolDefinition {
		return NotificationsSchema::send();
	}

	/**
	 * @param array<string,mixed> $arguments subject, optional message and link
	 * @param ToolContext $context authenticated actor, the only recipient
	 * @return array<string,mixed> MCP envelope with the read-back receipt
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->effect->apply($context->userId, $arguments);
	}
}
