<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;

/** Publishes files_search and delegates to the component that searches names or contents. */
final class SearchFiles implements Tool {
	/**
	 * @param \OCA\Mcp\Modules\Files\Reading\SearchFilesHandler $handler executor of the search by name or content
	 */
	public function __construct(private \OCA\Mcp\Modules\Files\Reading\SearchFilesHandler $handler) {
	}

	/** @return ToolDefinition static definition with the Files browser */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_search', 'module' => 'files', 'operation' => 'read',
				'description' => SearchMessages::tool(),
				'inputSchema' => FilesSchema::schema([
					'query' => ['type' => 'string', 'minLength' => 1, 'description' => SearchMessages::query()],
					'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25, 'description' => SearchMessages::limit()],
					'mode' => ['type' => 'string', 'enum' => ['auto', 'name', 'content'], 'default' => 'auto', 'description' => SearchMessages::mode()],
					'path' => ['type' => 'string', 'minLength' => 1, 'description' => SearchMessages::path()],
					'match' => ['type' => 'string', 'enum' => [FileSearch::SUBSTRING, FileSearch::PREFIX, FileSearch::EXACT], 'description' => SearchMessages::match()],
					'cursor' => ['type' => 'string', 'minLength' => 1, 'maxLength' => FileSearchCursor::MAX_LENGTH, 'description' => SearchMessages::cursor()],
				], ['query']),
				'ui' => new ToolUi(ChatAppResources::FILES_URI, ['model', 'app'], resultKey: FilesBrowserResult::KEY)]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> textual search result and structured browser entries
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
