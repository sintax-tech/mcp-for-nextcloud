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
use OCA\Mcp\Modules\Files\Importing\ImportAttachmentHandler;
use OCA\Mcp\Modules\Files\Importing\ImportAttachmentPreview;
use OCA\Mcp\Modules\Files\Integration\AttachmentImportProbe;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;

/**
 * Publishes files_import_attachment: a chat attachment saved as a new file. It exists only where the administrator
 * turned imports on and the transport qualifies (files.attachment_import), and it is listed and callable only with
 * files.import_url and files.create. Its `_meta` announces the `file` argument to ChatGPT (`openai/fileParams`).
 */
final class ImportAttachment implements WriteTool {
	/**
	 * @param ImportAttachmentHandler $handler the confirmed download and creation
	 * @param ImportAttachmentPreview $plans the plan without effect
	 */
	public function __construct(private ImportAttachmentHandler $handler, private ImportAttachmentPreview $plans) {
	}

	/** @return ToolDefinition the static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_import_attachment', 'module' => 'files', 'operation' => 'import_url',
			'grantAllOf' => ['create'], 'requires' => [AttachmentImportProbe::KEY], 'meta' => ['openai/fileParams' => ['file']],
			'description' => ImportMessages::importTool(),
			'inputSchema' => FilesSchema::schema([
				'file' => FilesSchema::attachment(),
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => CreationMessages::newFilePath()],
				'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
			], ['file', 'path'])]);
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
