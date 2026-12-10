<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;

/** Publishes files_list and delegates to the component that lists directory entries and their access metadata. */
final class ListFiles implements Tool {
	/**
	 * @param \OCA\Mcp\Modules\Files\Reading\ListFilesHandler $handler executor that lists directory entries and their access metadata
	 */
	public function __construct(private \OCA\Mcp\Modules\Files\Reading\ListFilesHandler $handler) {
	}

	/** @return ToolDefinition static definition with optional pagination */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_list', 'module' => 'files', 'operation' => 'read',
				'description' => ReadingMessages::listTool(),
				'inputSchema' => FilesSchema::schema([
					'path' => ['type' => 'string', 'default' => '/', 'description' => \OCA\Mcp\Modules\Files\Presentation\FilesMessages::path()],
					'limit' => FilesSchema::limit(FilesBrowserResult::MAX_PAGE_SIZE, null, ReadingMessages::listLimit()),
					'offset' => FilesSchema::offset(ReadingMessages::listOffset()),
				]),
				'ui' => new ToolUi(ChatAppResources::FILES_URI, ['model', 'app'], resultKey: FilesBrowserResult::KEY)]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> textual listing and structured browser page
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
