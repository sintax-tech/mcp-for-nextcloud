<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Modules\Files\Transfer\DownloadFileHandler;

/** Publishes files_download: the bytes of one small visible file as an embedded resource, under files.read. */
final class DownloadFile implements Tool {
	/** @param DownloadFileHandler $handler the bounded, read-only delivery */
	public function __construct(private DownloadFileHandler $handler) {
	}

	/** @return ToolDefinition the static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_download', 'module' => 'files', 'operation' => 'read',
			'description' => TransferMessages::downloadTool(),
			'inputSchema' => FilesSchema::schema(['path' => ['type' => 'string', 'minLength' => 1, 'description' => FilesMessages::path()]], ['path'])]);
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> the metadata and the embedded resource
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
