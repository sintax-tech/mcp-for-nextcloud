<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Presentation\DeckTrashSchema;
use OCA\Mcp\Modules\Deck\Trash\{RestoreItemHandler, RestoreItemPreview};

/** Deck catalog entry for restoring a deleted item. */
final class RestoreItem implements WriteTool {
	/** @param RestoreItemHandler $handler Confirmed write. @param RestoreItemPreview $planner Read-only plan. */
	public function __construct(private RestoreItemHandler $handler, private RestoreItemPreview $planner) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return DeckTrashSchema::restore();
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->preview($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute($arguments, $context->userId);
	}
}
