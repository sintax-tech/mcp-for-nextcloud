<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Alignment\CompareLabelsHandler;
use OCA\Mcp\Modules\Deck\Presentation\AlignmentSchema;

/** Publishes read-only cross-board label comparison. */
final class CompareLabels implements Tool {
	/** @param CompareLabelsHandler $handler Scoped comparison. */
	public function __construct(private CompareLabelsHandler $handler) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return AlignmentSchema::tool(false);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute($arguments, $context->userId);
	}
}
