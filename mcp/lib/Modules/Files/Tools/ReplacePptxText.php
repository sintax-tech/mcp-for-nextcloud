<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Files\Office\Pptx\ReplacePptxHandler;
use OCA\Mcp\Modules\Files\Office\Pptx\ReplacePptxPreview;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxParagraph;

/** Publishes `files_office_pptx_replace` behind `files.office_edit`, paired with `files.edit` and a signed plan. */
final class ReplacePptxText implements WriteTool {
	/**
	 * @param ReplacePptxHandler $handler confirmed replacement executor
	 * @param ReplacePptxPreview $preview read-only planner
	 */
	public function __construct(private ReplacePptxHandler $handler, private ReplacePptxPreview $preview) {
	}

	/** @return ToolDefinition PPTX replacement write definition, denied by default */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition([
			'name' => 'files_office_pptx_replace',
			'module' => 'files',
			'operation' => 'office_edit',
			'destructiveHint' => true,
			'description' => OfficePptxMessages::replaceTool(),
			'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => FilesMessages::path()],
				'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => PptxParagraph::MAX_FIND_BYTES, 'description' => OfficePptxMessages::find()],
				'replace' => ['type' => 'string', 'maxLength' => PptxParagraph::MAX_REPLACE_BYTES, 'description' => OfficePptxMessages::replace()],
				'slide' => ['type' => 'integer', 'minimum' => 1, 'description' => OfficePptxMessages::slide()],
				'occurrence' => ['type' => 'integer', 'minimum' => 1, 'description' => OfficePptxMessages::occurrence()],
				'notes' => ['type' => 'boolean', 'default' => false, 'description' => OfficePptxMessages::notes()],
				'etag' => ['type' => 'string', 'description' => FilesMessages::etag()],
				'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
				PlanState::ARGUMENT => PlanState::property(),
			], ['path', 'find', 'replace']),
		]);
	}

	/**
	 * @param array<string, mixed> $arguments validated confirmed tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> JSON receipt or shared-write confirmation
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return ToolResult::json($this->handler->handle($arguments, $context->userId));
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> signed plan or occurrence disambiguation plan
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->plan($arguments, $context->userId);
	}
}
