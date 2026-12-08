<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Mail\Tagging\{SetTagsHandler, SetTagsPreview};
use OCA\Mcp\Modules\Mail\Presentation\{MailSchema, MailTagMessages};

/** Publishes one-message tag changes with independent tag and message grants. */
final class SetTags implements WriteTool {
	/** @param SetTagsHandler $work Native effect. @param SetTagsPreview $plans Effect-free approval. */
	public function __construct(private SetTagsHandler $work, private SetTagsPreview $plans) {}
	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		$list = ['type' => 'array', 'maxItems' => 20, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 1]];
		return MailSchema::definition('mail_set_tags', 'tags', MailTagMessages::SET_TOOL, [
			'message_id' => MailSchema::id('One selected message id, from a listing, search or thread. Also requires mail.messages.'),
			'add' => $list + ['description' => 'Existing tag ids to add; omit to add none.'],
			'remove' => $list + ['description' => 'Existing tag ids to remove; omit to remove none. A tag cannot occur in both lists.'],
			'plan_state' => MailSchema::planState(),
		], ['message_id'], argumentGrants: ['message_id' => 'messages']);
	}
	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array { return $this->work->handle($arguments, $context->userId); }
	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array { return $this->plans->plan($arguments, $context->userId); }
}
