<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Tables\Presentation\NodeShareSchema;
use OCA\Mcp\Modules\Tables\Sharing\{UpdateShareHandler, UpdateSharePreview};

/** Publishes and delegates the partial update of a user or group share. */
final class UpdateShare implements WriteTool {
	/** @param UpdateShareHandler $handler Confirmed effect. @param UpdateSharePreview $preview Read-only plan. */
	public function __construct(private UpdateShareHandler $handler, private UpdateSharePreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition { return NodeShareSchema::definition(true); }

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->preview($arguments, $context->userId);
	}
}
