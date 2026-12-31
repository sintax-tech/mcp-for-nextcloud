<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Mail\Editing\{MailFlagBatchRequest, MailFlagTools, SetFlagsBatchHandler, SetFlagsBatchPreview};
use OCA\Mcp\Modules\Mail\Integration\MailFlagBatchSupport;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailSchema};

/** Marks a list of messages of one mail folder read or flagged. */
final class SetFlagsBatch implements WriteTool {
	/** @param SetFlagsBatchHandler $handler confirmed changes @param SetFlagsBatchPreview $preview read-only plan */
	public function __construct(private SetFlagsBatchHandler $handler, private SetFlagsBatchPreview $preview) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return MailSchema::definition(MailFlagBatchRequest::TOOL, MailFlagTools::OPERATION, MailFlagBatchMessages::TOOL,
			MailFlagBatchRequest::properties(), [MailFlagBatchRequest::IDS], requires: [MailFlagBatchSupport::KEY]);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->plan($arguments, $context->userId);
	}
}
