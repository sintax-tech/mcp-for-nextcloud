<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Creation;

use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;
use OCA\Mcp\Modules\Deck\DeckExecutionContext;

/** Previews a native comment through the existing Deck preview refusal boundary. */
final class CreateCommentPreview {
	/** @param DeckExecutionContext $execution Maps preview failures and supplies the caller timezone.
	 * @param CommentPreparation $preparation Current card, reply, audience and mention facts. */
	public function __construct(private DeckExecutionContext $execution, private CommentPreparation $preparation) {}

	/** @param array<string,mixed> $arguments Validated comment arguments.
	 * @param string $actor Authenticated account.
	 * @return array<string,mixed> Read-only publication plan and signature. */
	public function plan(array $arguments, string $actor): array {
		return $this->execution->preview(CreateCommentHandler::TOOL,
			fn (): array => DeckCommentText::displayPlan($this->preparation->prepare($arguments, $actor)), $actor);
	}
}
