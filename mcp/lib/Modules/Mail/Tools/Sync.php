<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Mail\Presentation\{MailSchema, MailSyncMessages};
use OCA\Mcp\Modules\Mail\Reading\MailSynchronize;

/** Publishes the read-granted native cache refresh. */
final class Sync implements Tool {
	/** @param MailSynchronize $work Scoped native refresh. */
	public function __construct(private MailSynchronize $work) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return MailSchema::definition('mail_sync', 'read', MailSyncMessages::TOOL, [
			'scope' => ['type' => 'string', 'enum' => ['mailbox', 'folders', 'account']],
			'account_id' => MailSchema::id('Owned account ID. Required for folders and account scopes.'),
			'mailbox_id' => MailSchema::id('Folder ID. Required for mailbox scope.'),
		], ['scope']);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return ToolResult::json($this->work->run($context->userId, $arguments['scope'], $arguments['account_id'] ?? null, $arguments['mailbox_id'] ?? null));
	}
}
