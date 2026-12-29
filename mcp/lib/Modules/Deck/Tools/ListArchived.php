<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Presentation\DeckTrashSchema;
use OCA\Mcp\Modules\Deck\Trash\ListTrashHandler;

/** Deck catalog entry for listing archived cards. */
final class ListArchived implements Tool {
	/** @param ListTrashHandler $handler Scoped paginated reader. */
	public function __construct(private ListTrashHandler $handler) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return DeckTrashSchema::listing(true);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->list($arguments, $context->userId, true);
	}
}
