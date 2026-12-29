<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Tables\Deletion\{DeleteViewHandler, DeleteViewPreview};
use OCA\Mcp\Modules\Tables\Presentation\DeletionSchema;

/** Publishes and delegates tables_delete_view. */
final class DeleteView implements WriteTool {
	/**
	 * @param DeleteViewHandler $handler confirmed deletion
	 * @param DeleteViewPreview $preview effect-free plan
	 */
	public function __construct(private DeleteViewHandler $handler, private DeleteViewPreview $preview) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return DeletionSchema::view();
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
