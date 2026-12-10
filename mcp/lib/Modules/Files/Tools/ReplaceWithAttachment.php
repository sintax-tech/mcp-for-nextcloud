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
use OCA\Mcp\Modules\Files\Importing\ReplaceWithAttachmentHandler;
use OCA\Mcp\Modules\Files\Importing\ReplaceWithAttachmentPreview;
use OCA\Mcp\Modules\Files\Integration\AttachmentImportProbe;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;

/**
 * Publishes files_replace_with_attachment: an existing file replaced by a chat attachment, through the protected
 * replacement of Files. It exists only with files.attachment_import, and it is listed and callable only with
 * files.import_url and files.edit. Its `_meta` announces the `file` argument to ChatGPT (`openai/fileParams`).
 */
final class ReplaceWithAttachment implements WriteTool {
	/**
	 * @param ReplaceWithAttachmentHandler $handler the confirmed download and replacement
	 * @param ReplaceWithAttachmentPreview $plans the plan without effect
	 */
	public function __construct(private ReplaceWithAttachmentHandler $handler, private ReplaceWithAttachmentPreview $plans) {
	}

	/** @return ToolDefinition the static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_replace_with_attachment', 'module' => 'files', 'operation' => 'import_url',
			'grantAllOf' => ['edit'], 'requires' => [AttachmentImportProbe::KEY], 'meta' => ['openai/fileParams' => ['file']],
			'destructiveHint' => true,
			'description' => ImportMessages::replaceTool(),
			'inputSchema' => FilesSchema::schema([
				'file' => FilesSchema::attachment(),
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => ImportMessages::existingPath()],
				'etag' => ['type' => 'string', 'description' => FilesMessages::etag()],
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
