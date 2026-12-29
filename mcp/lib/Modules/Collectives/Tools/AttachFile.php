<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Collectives\Attaching\{AttachFileHandler, AttachFilePlan, AttachFilePreview};
use OCA\Mcp\Modules\Collectives\Presentation\{AttachmentMessages, CollectivesSchema};
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/** Copies a Files item into the attachment directory of a Collectives page. */
final class AttachFile implements WriteTool {
	/** @param AttachFileHandler $handler confirmed copy @param AttachFilePreview $preview read-only plan */
	public function __construct(private AttachFileHandler $handler, private AttachFilePreview $preview) {
	}

	/** @return ToolDefinition the attachment schema under the existing Collectives edit grant */
	public static function definition(): ToolDefinition {
		return CollectivesSchema::definition(AttachFilePlan::TOOL, 'edit', AttachmentMessages::DESCRIPTION, [
			'collective_id' => CollectivesSchema::collectiveId(),
			'page_id' => CollectivesSchema::pageId(),
			'source_path' => ['type' => 'string', 'minLength' => 1, 'description' => 'Path of the existing file in your Nextcloud Files.'],
			'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Optional attachment filename. Defaults to the source filename.'],
			PlanState::ARGUMENT => PlanState::property(),
		], ['collective_id', 'page_id', 'source_path'], descriptionHints: ['collectives_attach_files' => AttachmentMessages::PREFER_BATCH]);
	}

	/** @param array<string,mixed> $arguments validated arguments @param ToolContext $context actor @return array<string,mixed> MCP receipt */
	public function execute(array $arguments, ToolContext $context): array {
		return NodeAccess::run(fn (): array => ToolResult::json($this->handler->handle($context->userId, $arguments)));
	}

	/** @param array<string,mixed> $arguments validated arguments @param ToolContext $context actor @return array<string,mixed> signed plan */
	public function preview(array $arguments, ToolContext $context): array {
		return NodeAccess::run(fn (): array => $this->preview->plan($context->userId, $arguments));
	}
}
