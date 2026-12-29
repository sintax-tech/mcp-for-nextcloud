<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, TablesSchema};
use OCA\Mcp\Modules\Tables\Reading\ListRelationTargetsHandler;

/** Publishes and delegates tables_list_relation_targets. */
final class ListRelationTargets implements Tool {
	/** @param ListRelationTargetsHandler $handler the read operation */
	public function __construct(private ListRelationTargetsHandler $handler) {
	}

	/** {@inheritDoc} It only reads, but serves whoever may change the structure, so it needs the schema grant too. */
	public static function definition(): ToolDefinition {
		return TablesSchema::definition(ListRelationTargetsHandler::TOOL, RelationMessages::TOOL_TARGETS, TablesSchema::page('targets'),
			requires: [TablesWriteCapabilities::RELATION], grantAllOf: ['schema']);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
