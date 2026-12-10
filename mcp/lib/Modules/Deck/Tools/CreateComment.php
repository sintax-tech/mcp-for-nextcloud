<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Deck\Creation\CommentPreparation;
use OCA\Mcp\Modules\Deck\Creation\CreateCommentHandler;
use OCA\Mcp\Modules\Deck\Creation\CreateCommentPreview;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;

/** Publishes a root Deck comment or reply after explicit approval. */
final class CreateComment implements WriteTool {
	/** @param CreateCommentHandler $handler Verified native publication.
	 * @param CreateCommentPreview $preview Read-only publication plan. */
	public function __construct(private CreateCommentHandler $handler, private CreateCommentPreview $preview) {}

	/** @return ToolDefinition Write schema gated by deck.comments.write. */
	public static function definition(): ToolDefinition {
		return DeckSchema::commentDefinition(
			CreateCommentHandler::TOOL,
			'comments.write',
			'Post a Deck card comment or reply. The preview shows the board audience and mentions. After explicit approval, repeat with confirm:true and its plan_state.'
				. DeckRefusalMessages::CONFIRM_SHARED_DESCRIPTION,
			[
				'message' => DeckSchema::string('Comment text. Use exact account IDs for @mentions and quote IDs containing spaces.', 1, CommentPreparation::MAX_MESSAGE),
				'reply_to' => DeckSchema::integer('ID of an existing comment on this card to reply to.', 1),
				PlanState::ARGUMENT => PlanState::property(),
				'confirm_shared' => DeckSchema::confirmShared(),
			],
			['message'],
			destructive: true,
		);
	}

	/** @param array<string,mixed> $arguments Validated confirmed publication arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Verified publication result. */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** @param array<string,mixed> $arguments Validated publication arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Current signed plan. */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->plan($arguments, $context->userId);
	}
}
