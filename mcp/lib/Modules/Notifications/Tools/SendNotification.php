<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Notifications\Presentation\NotificationsSchema;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationHandler;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;

/** Publishes notifications_send: one native notification to the authenticated user only, after a confirmed plan. */
final class SendNotification implements WriteTool {
	/**
	 * @param SendNotificationHandler $effect the confirmed send
	 * @param SendNotificationPreview $plans the inert plan
	 */
	public function __construct(private SendNotificationHandler $effect, private SendNotificationPreview $plans) {
	}

	/** @return ToolDefinition subject, optional message and link; no recipient */
	public static function definition(): ToolDefinition {
		return NotificationsSchema::send();
	}

	/**
	 * @param array<string,mixed> $arguments subject, message, link and confirm
	 * @param ToolContext $context authenticated actor, the only recipient
	 * @return array<string,mixed> MCP envelope with the read-back receipt
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->effect->apply($context->userId, $arguments);
	}

	/**
	 * @param array<string,mixed> $arguments subject, message and link, without an effect
	 * @param ToolContext $context authenticated actor
	 * @return array<string,mixed> plan
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->describe($context->userId, $arguments);
	}
}
