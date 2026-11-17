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
use OCA\Mcp\Modules\Files\Tagging\ListVisibleTagsHandler;

/** Publishes files_list_visible_tags and delegates to the component that pages the native catalog of visible tags. */
final class ListVisibleTags implements Tool {
	/**
	 * @param ListVisibleTagsHandler $handler executor that reads the native catalog of user-visible tags
	 */
	public function __construct(private ListVisibleTagsHandler $handler) {
	}

	/** @return ToolDefinition static definition, under the existing files.read grant */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_list_visible_tags', 'module' => 'files', 'operation' => 'read',
			'description' => TaggingMessages::listVisibleTagsTool(),
			'inputSchema' => FilesSchema::schema([
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ListVisibleTagsHandler::MAX_LIMIT,
					'default' => ListVisibleTagsHandler::DEFAULT_LIMIT, 'description' => TaggingMessages::visibleTagsLimit()],
				'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => TaggingMessages::visibleTagsOffset()],
			])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> one page of the visible tags
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
