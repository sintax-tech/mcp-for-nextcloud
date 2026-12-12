<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Modules\Files\Creation\UploadBase64Action;
use OCA\Mcp\Modules\Files\Creation\UploadBase64Preview;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;

/** Publishes files_upload_base64 and delegates to the component that creates a file from a base64 payload. */
final class UploadBase64 implements WriteTool {
	/**
	 * @param UploadBase64Action $handler executor that creates a file from a base64 payload
	 * @param UploadBase64Preview $plans read-only planner for this write operation
	 */
	public function __construct(private UploadBase64Action $handler, private UploadBase64Preview $plans) {
	}

	/** @return ToolDefinition unchanged static definition */
	public static function definition(): ToolDefinition {
		$confirmShared = ['type' => 'boolean', 'description' => FilesMessages::confirmShared()];
		return FilesSchema::definition(['name' => 'files_upload_base64', 'module' => 'files', 'operation' => 'create',
				'description' => CreationMessages::uploadBase64Tool(),
				'inputSchema' => FilesSchema::schema([
					'path' => ['type' => 'string', 'minLength' => 1, 'description' => CreationMessages::newFilePath()],
					'content_base64' => ['type' => 'string', 'description' => CreationMessages::contentBase64()],
					'confirm_shared' => $confirmShared,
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
