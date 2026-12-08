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
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationEffect;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;

/** Publishes notifications_send. The plan and the effect are different collaborators. */
final class SendNotification implements WriteTool {
	/**
	 * @param SendNotificationEffect $effect the confirmed send
	 * @param SendNotificationPreview $plans the inert plan
	 */
	public function __construct(private SendNotificationEffect $effect, private SendNotificationPreview $plans) {
	}

	/** @return ToolDefinition strict subject schema and the native send gate */
	public static function definition(): ToolDefinition {
		return NotificationsSchema::send();
	}

	/**
	 * @param array<string,mixed> $arguments subject, optional message and link, and confirm
	 * @param ToolContext $context authenticated actor
	 * @return array<string,mixed> MCP envelope
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->effect->apply($context->userId, $arguments);
	}

	/**
	 * @param array<string,mixed> $arguments subject, optional message and link, without an effect
	 * @param ToolContext $context authenticated actor
	 * @return array<string,mixed> plan
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->describe($context->userId, $arguments);
	}
}
