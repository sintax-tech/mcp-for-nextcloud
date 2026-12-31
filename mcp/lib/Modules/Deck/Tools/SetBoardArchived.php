<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Deck\Organization\{BoardEditHandler, BoardEditPlan};
use OCA\Mcp\Modules\Deck\Presentation\BoardEditSchema;

/** Catalog entry for the confirmed Deck board management operation. */
final class SetBoardArchived implements WriteTool {
	private const TOOL = BoardEditPlan::ARCHIVE;

	/** @param BoardEditHandler $handler Native effect. @param BoardEditPlan $planner Read-only preview. */
	public function __construct(private BoardEditHandler $handler, private BoardEditPlan $planner) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return BoardEditSchema::definition(self::TOOL);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->preview(self::TOOL, $arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute(self::TOOL, $arguments, $context->userId);
	}
}
