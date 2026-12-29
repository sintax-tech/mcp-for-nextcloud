<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Tables\Deletion\{DeleteRowHandler, DeleteRowPreview};
use OCA\Mcp\Modules\Tables\Presentation\DeletionSchema;

/** Publishes and delegates tables_delete_row. */
final class DeleteRow implements WriteTool {
	/**
	 * @param DeleteRowHandler $handler confirmed deletion
	 * @param DeleteRowPreview $preview effect-free plan
	 */
	public function __construct(private DeleteRowHandler $handler, private DeleteRowPreview $preview) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return DeletionSchema::row();
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->preview($arguments, $context->userId);
	}
}
