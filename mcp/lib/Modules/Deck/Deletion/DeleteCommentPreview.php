<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Deletion;

use OCA\Mcp\Modules\Deck\Presentation\DeckCommentChangeText;
use OCA\Mcp\Modules\Deck\Writing\CommentChangePreparation;
use OCA\Mcp\Modules\Deck\DeckExecutionContext;

/** Previews the comment delete operation through the existing Deck preview refusal boundary. */
final class DeleteCommentPreview {
	/** @param DeckExecutionContext $execution Maps preview failures and supplies the caller timezone.
	 * @param CommentChangePreparation $preparation Current card, comment and audience facts. */
	public function __construct(private DeckExecutionContext $execution, private CommentChangePreparation $preparation) {}

	/** @param array<string,mixed> $arguments Validated comment arguments.
	 * @param string $actor Authenticated account.
	 * @return array<string,mixed> Read-only change plan and signature. */
	public function plan(array $arguments, string $actor): array {
		return $this->execution->preview(DeleteCommentHandler::TOOL,
			fn (): array => DeckCommentChangeText::display($this->preparation->prepare(DeleteCommentHandler::TOOL, $arguments, $actor)), $actor);
	}
}
