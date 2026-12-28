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
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Modules\Files\Transfer\UploadBase64Handler;
use OCA\Mcp\Modules\Files\Transfer\UploadBase64Preview;

/** Publishes files_upload_base64: a new small file from base64 content, under files.create like files_upload. */
final class UploadBase64 implements WriteTool {
	/**
	 * @param UploadBase64Handler $handler the confirmed write
	 * @param UploadBase64Preview $plans the plan without effect
	 */
	public function __construct(private UploadBase64Handler $handler, private UploadBase64Preview $plans) {
	}

	/** @return ToolDefinition the static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_upload_base64', 'module' => 'files', 'operation' => 'create',
			'description' => TransferMessages::uploadTool(),
			'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => CreationMessages::newFilePath()],
				'content_base64' => ['type' => 'string', 'minLength' => 1, 'description' => TransferMessages::content()],
				'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
			], ['path', 'content_base64'])]);
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> the receipt
	 */
	public function execute(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> the plan
	 */
	public function preview(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
