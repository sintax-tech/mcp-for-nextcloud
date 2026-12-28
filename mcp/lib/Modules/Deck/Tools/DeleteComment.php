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
use OCA\Mcp\Modules\Deck\Deletion\DeleteCommentHandler;
use OCA\Mcp\Modules\Deck\Deletion\DeleteCommentPreview;
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;

/** Changes a Deck comment owned by the caller after explicit approval. */
final class DeleteComment implements WriteTool {
	/** @param DeleteCommentHandler $handler Verified native change.
	 * @param DeleteCommentPreview $preview Read-only change plan. */
	public function __construct(private DeleteCommentHandler $handler, private DeleteCommentPreview $preview) {}

	/** @return ToolDefinition Write schema gated by deck.comments.write. */
	public static function definition(): ToolDefinition {
		return DeckSchema::commentChangeDefinition(
			DeleteCommentHandler::TOOL,
			'Permanently delete your own comment on a Deck card. Replies remain on the card.',
			'deck.comment-delete',
			[],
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
