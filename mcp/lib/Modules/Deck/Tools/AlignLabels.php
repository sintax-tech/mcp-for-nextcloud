<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Deck\Editing\{AlignLabelsHandler, AlignLabelsPreview};
use OCA\Mcp\Modules\Deck\Presentation\AlignmentSchema;

/** Publishes confirmed cross-board label alignment. */
final class AlignLabels implements WriteTool {
	/** @param AlignLabelsHandler $handler Native batch effect. @param AlignLabelsPreview $plans Read-only preflight. */
	public function __construct(private AlignLabelsHandler $handler, private AlignLabelsPreview $plans) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return AlignmentSchema::tool(true);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->preview($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute($arguments, $context->userId);
	}
}
