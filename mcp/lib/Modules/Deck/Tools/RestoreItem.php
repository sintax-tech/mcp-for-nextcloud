<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Presentation\DeckTrashSchema;
use OCA\Mcp\Modules\Deck\Trash\RestoreItemHandler;

final class RestoreItem implements WriteTool {
	public function __construct(private RestoreItemHandler $handler) {}

	public static function definition(): ToolDefinition {
		return DeckTrashSchema::restore();
	}

	public function preview(array $arguments, ToolContext $context): array {
		return $this->handler->preview($arguments, $context->userId);
	}

	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute($arguments, $context->userId);
	}
}
