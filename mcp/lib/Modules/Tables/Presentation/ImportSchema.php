<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Tables\Importing\ImportPlan;
use OCA\Mcp\Modules\Tables\Integration\{TablesServices, TablesWriteCapabilities};
use OCA\Mcp\Modules\Tables\TablesModule;

/** Published schema of the import. */
final class ImportSchema {
	/** Prevents construction of this fixed schema. */
	private function __construct() {
	}

	/** @return ToolDefinition tables_import_file, listed only with both grants: importing rows and reading files */
	public static function definition(): ToolDefinition {
		return new ToolDefinition(name: ImportPlan::TOOL, module: TablesModule::MODULE, operation: 'import_file', description: ImportMessages::TOOL, inputSchema: [
			'type' => 'object',
			'properties' => [
				'table_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the table, as tables_list_tables returns it.'],
				'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => ImportMessages::PATH],
				'confirm_shared' => ['type' => 'boolean', 'description' => ImportMessages::CONFIRM_SHARED],
				PlanState::ARGUMENT => PlanState::property(),
			],
			'additionalProperties' => false,
			'required' => ['table_id', 'path'],
		], app: TablesServices::APP_ID, requires: [TablesWriteCapabilities::IMPORT], grantAllOf: ['import_file'], moduleGrantsAnyOf: ['files' => 'read']);
	}
}
