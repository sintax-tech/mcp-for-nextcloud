<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Tools;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Files\Office\Docx\DocxReplaceAction;
use OCA\Mcp\Modules\Files\Office\Docx\DocxReplacePlan;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
/** Publishes the protected DOCX snippet editor. */
final class OfficeDocxReplace implements WriteTool {
	/** @param DocxReplaceAction $handler confirmed writer @param DocxReplacePlan $plans preview */
	public function __construct(private DocxReplaceAction $handler, private DocxReplacePlan $plans) {}
	/** @return ToolDefinition DOCX tool */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => DocxReplacePlan::TOOL, 'module' => 'files', 'operation' => 'office_edit',
			'description' => 'Replace one text occurrence in a DOCX body, tables, headers or footers, including text split across runs. Keeps the first run formatting. Requires files.office_edit and files.edit. Edits DOCX and DOCM, preserving existing macros and reporting them in the plan. Refuses ISO Strict Word documents, markup compatibility in package relationships, protected boundaries, signed, encrypted or tracked-change documents. Plan first; confirm with plan_state. Maximum 100 matches; protected matches are listed separately and editable occurrences alone are numbered. Non-overlapping search. Limits: 12 MiB stored, 32 MiB expanded, 3 MiB per scanned XML part, 12 MiB of scanned XML total, 36 MiB for expanded bytes plus scanned XML bytes and a shared weighted XML budget. Choose occurrence when ambiguous. Backup and native versioning follow Files policy.',
			'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1],
				'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16384],
				'replace' => ['type' => 'string', 'maxLength' => 65536, 'description' => 'Replacement text; empty deletes. No line breaks or tabs. Bidi and control characters are removed.'],
				'occurrence' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
				PlanState::ARGUMENT => PlanState::property(),
				'etag' => ['type' => 'string'], 'confirm_shared' => ['type' => 'boolean'],
			], ['path', 'find', 'replace'])]);
	}
	/** @param array<string,mixed> $arguments validated input @param ToolContext $context actor @return array<string,mixed> receipt */
	public function execute(array $arguments, ToolContext $context): array { return $this->handler->handle($arguments, $context->userId); }
	/** @param array<string,mixed> $arguments validated input @param ToolContext $context actor @return array<string,mixed> plan */
	public function preview(array $arguments, ToolContext $context): array { return $this->plans->plan($arguments, $context->userId); }
}
