<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Mail\Reading\ListTagsHandler;
use OCA\Mcp\Modules\Mail\Presentation\{MailSchema, MailTagMessages};

/** Publishes the read-only Mail tag catalogue. */
final class ListTags implements Tool {
	/** @param ListTagsHandler $work Scoped native read. */
	public function __construct(private ListTagsHandler $work) {}
	/** {@inheritDoc} */
	public static function definition(): ToolDefinition { return MailSchema::definition('mail_list_tags', 'read', MailTagMessages::LIST_TOOL, ['account_id' => MailSchema::id('An admitted account id. Tags are shared across this user\'s accounts, as in the Mail app.')], ['account_id'], ['messages']); }
	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array { return $this->work->handle($arguments, $context->userId); }
}
