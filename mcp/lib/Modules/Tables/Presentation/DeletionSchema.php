<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;

/** Published schemas of the two deletions. */
final class DeletionSchema {
	/** Prevents construction of these fixed schemas. */
	private function __construct() {
	}

	/** @return ToolDefinition tables_delete_row */
	public static function row(): ToolDefinition {
		return self::definition('tables_delete_row', DeletionMessages::TOOL_ROW, TablesSchema::columns()
			+ ['row_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the row, as tables_list_rows returns it.']], 'row_id');
	}

	/** @return ToolDefinition tables_delete_view */
	public static function view(): ToolDefinition {
		return self::definition('tables_delete_view', DeletionMessages::TOOL_VIEW,
			['view_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the view, as tables_list_views returns it.']], 'view_id');
	}

	/**
	 * @param string $name published tool name
	 * @param string $description published description
	 * @param array<string, mixed> $properties arguments that name what is deleted
	 * @param string $required the required one
	 * @return ToolDefinition closed definition under the delete grant
	 */
	private static function definition(string $name, string $description, array $properties, string $required): ToolDefinition {
		return TablesSchema::definition($name, $description, $properties + [
			'confirm_shared' => ['type' => 'boolean', 'description' => DeletionMessages::CONFIRM_SHARED],
			PlanState::ARGUMENT => PlanState::property(),
		], 'delete', [$required], true, [TablesWriteCapabilities::DELETION]);
	}
}
