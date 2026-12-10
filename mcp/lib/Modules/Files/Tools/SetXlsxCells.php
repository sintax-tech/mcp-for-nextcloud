<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSetCellsAction;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSetCellsPreview;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\XlsxEditingMessages;

/** Publishes files_office_xlsx_set_cells and delegates to the component that writes cells of an XLSX workbook in place. */
final class SetXlsxCells implements WriteTool {
	/**
	 * @param XlsxSetCellsAction $handler executor that writes the confirmed cells once and reads them back
	 * @param XlsxSetCellsPreview $plans read-only planner for this write operation
	 */
	public function __construct(private XlsxSetCellsAction $handler, private XlsxSetCellsPreview $plans) {
	}

	/** @return ToolDefinition static definition under files.office_edit (files.edit is checked by the handler) */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_office_xlsx_set_cells', 'module' => 'files', 'operation' => 'office_edit',
			'description' => XlsxEditingMessages::tool(),
			'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => XlsxEditingMessages::path()],
				'sheet' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => XlsxEditingMessages::sheet()],
				'cells' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => XlsxCellInput::MAX_CELLS,
					'additionalProperties' => ['type' => ['string', 'number', 'boolean']], 'description' => XlsxEditingMessages::cells()],
				'etag' => ['type' => 'string', 'description' => FilesMessages::etag()],
				'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
			], ['path', 'sheet', 'cells'])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> unchanged result
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> unchanged plan
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
