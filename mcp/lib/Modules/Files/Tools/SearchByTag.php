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
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCA\Mcp\Modules\Files\Searching\SearchByTagHandler;
use OCA\Mcp\Modules\Files\Searching\TagSearchCursor;

/** Publishes files_search_by_tag and delegates to the component that pages the files carrying one visible tag. */
final class SearchByTag implements Tool {
	/**
	 * @param SearchByTagHandler $handler executor of the native search by tag, confirmed per candidate
	 */
	public function __construct(private SearchByTagHandler $handler) {
	}

	/** @return ToolDefinition static definition, under the existing files.read grant */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_search_by_tag', 'module' => 'files', 'operation' => 'read',
			'description' => TaggingMessages::searchByTagTool(),
			'inputSchema' => FilesSchema::schema([
				'tag' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => TaggingMessages::searchTagName()],
				'folder' => ['type' => 'string', 'minLength' => 1, 'description' => TaggingMessages::searchFolder()],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => SearchByTagHandler::MAX_LIMIT,
					'default' => SearchByTagHandler::DEFAULT_LIMIT, 'description' => TaggingMessages::searchLimit()],
				'cursor' => ['type' => 'string', 'minLength' => 1, 'maxLength' => TagSearchCursor::MAX_LENGTH, 'description' => TaggingMessages::searchCursor()],
			], ['tag'])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> one page of the files carrying the tag
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
