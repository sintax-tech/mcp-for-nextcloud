<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Deck\Creation\CommentPreparation;
use OCA\Mcp\Modules\Deck\Editing\EditCommentHandler;
use OCA\Mcp\Modules\Deck\Editing\EditCommentPreview;
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;

/** Changes a Deck comment owned by the caller after explicit approval. */
final class EditComment implements WriteTool {
	/** @param EditCommentHandler $handler Verified native change.
	 * @param EditCommentPreview $preview Read-only change plan. */
	public function __construct(private EditCommentHandler $handler, private EditCommentPreview $preview) {}

	/** @return ToolDefinition Write schema gated by deck.comments.write. */
	public static function definition(): ToolDefinition {
		return DeckSchema::commentChangeDefinition(
			EditCommentHandler::TOOL,
			'Edit your own comment on a Deck card. The preview shows the old and new text and parsed mentions.',
			'deck.comment-edit',
			['message' => DeckSchema::string('New text for this comment.', 1, CommentPreparation::MAX_MESSAGE)],
		);
	}

	/** @param array<string,mixed> $arguments Validated confirmed change arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Verified change result. */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** @param array<string,mixed> $arguments Validated change arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Current signed plan. */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->plan($arguments, $context->userId);
	}
}
