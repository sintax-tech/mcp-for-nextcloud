<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Modules\Files\Editing\ReplaceBase64Action;
use OCA\Mcp\Modules\Files\Editing\ReplaceBase64Preview;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;

/** Publishes files_replace_base64 and delegates to the component that replaces a whole file from a base64 payload. */
final class ReplaceBase64 implements WriteTool {
	/**
	 * @param ReplaceBase64Action $handler executor that replaces a whole file from a base64 payload
	 * @param ReplaceBase64Preview $plans read-only planner for this write operation
	 */
	public function __construct(private ReplaceBase64Action $handler, private ReplaceBase64Preview $plans) {
	}

	/** @return ToolDefinition unchanged static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_replace_base64', 'module' => 'files', 'operation' => 'edit',
				'description' => EditingMessages::replaceBase64Tool(),
				'inputSchema' => FilesSchema::schema([
					'path' => ['type' => 'string', 'minLength' => 1, 'description' => \OCA\Mcp\Modules\Files\Presentation\ImportMessages::existingPath()],
					'content_base64' => ['type' => 'string', 'description' => CreationMessages::contentBase64()],
					'etag' => ['type' => 'string', 'description' => FilesMessages::etag()],
					'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
				], ['path', 'content_base64'])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> unchanged result
	 */
	public function execute(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> unchanged result
	 */
	public function preview(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
