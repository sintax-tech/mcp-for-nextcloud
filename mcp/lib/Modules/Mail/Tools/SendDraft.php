<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Mail\Presentation\MailSchema;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Sending\{SendDraftHandler, SendDraftPlan, SendDraftPreview};

/** Publishes the confirmed send of a native Mail draft. */
final class SendDraft implements WriteTool {
	/** @param SendDraftHandler $work Confirmed write. @param SendDraftPreview $plans Read-only plan. */
	public function __construct(private SendDraftHandler $work, private SendDraftPreview $plans) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return MailSchema::definition(SendDraftPlan::TOOL, 'send', MailSendDraftMessages::TOOL, [
			'draft_id' => MailSchema::id('Message ID of a synchronized draft in the account’s Drafts folder.'),
			'message_id' => MailSchema::id('Alias for draft_id. Supply either identifier, or both with the same value.'),
			'plan_state' => MailSchema::planState(),
		], argumentGrants: ['draft_id' => 'read', 'message_id' => 'read']);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->work->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
