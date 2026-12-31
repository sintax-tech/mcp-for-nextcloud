<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Tools;

use OCA\Mcp\Mcp\Batch\BatchPlan;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Collectives\Attaching\{AttachFilesHandler, AttachFilesPlan, AttachFilesPreview};
use OCA\Mcp\Modules\Collectives\Presentation\{AttachmentMessages, CollectivesSchema};
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/** Copies a list of Files items into the attachment directory of one Collectives page. */
final class AttachFiles implements WriteTool {
	/** @param AttachFilesHandler $handler confirmed copies @param AttachFilesPreview $preview read-only plan */
	public function __construct(private AttachFilesHandler $handler, private AttachFilesPreview $preview) {
	}

	/** @return ToolDefinition the list schema under the existing Collectives edit grant */
	public static function definition(): ToolDefinition {
		return CollectivesSchema::definition(AttachFilesPlan::TOOL, 'edit', AttachmentMessages::BATCH_DESCRIPTION, [
			'collective_id' => CollectivesSchema::collectiveId(),
			'page_id' => CollectivesSchema::pageId(),
			AttachFilesPlan::FILES => ['type' => 'array', 'minItems' => 1, 'maxItems' => BatchPlan::MAX_ITEMS, 'items' => [
				'type' => 'object',
				'properties' => [
					'source_path' => ['type' => 'string', 'minLength' => 1, 'description' => 'Path of the existing file in your Nextcloud Files.'],
					'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Optional attachment filename. Defaults to the source filename.'],
				],
				'required' => ['source_path'],
				'additionalProperties' => false,
			], 'description' => 'Files to copy, in the order their Markdown should come back. No file or name twice.'],
			PlanState::ARGUMENT => PlanState::property(),
		], ['collective_id', 'page_id', AttachFilesPlan::FILES]);
	}

	/** @param array<string,mixed> $arguments validated arguments @param ToolContext $context actor @return array<string,mixed> MCP receipt */
	public function execute(array $arguments, ToolContext $context): array {
		return NodeAccess::run(function () use ($arguments, $context): array {
			$receipt = $this->handler->handle($context->userId, $arguments);
			return ToolResult::structured(ToolResult::encode($receipt), $receipt);
		});
	}

	/** @param array<string,mixed> $arguments validated arguments @param ToolContext $context actor @return array<string,mixed> signed plan */
	public function preview(array $arguments, ToolContext $context): array {
		return NodeAccess::run(fn (): array => $this->preview->plan($context->userId, $arguments));
	}
}
