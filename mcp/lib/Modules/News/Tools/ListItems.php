<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\News\Presentation\NewsMessages;
use OCA\Mcp\Modules\News\Presentation\NewsSchema;
use OCA\Mcp\Modules\News\Reading\ListItemsHandler;
use OCA\Mcp\Modules\News\Reading\NewsCursor;

/** Publishes `news_list_items`: filtered, paginated article metadata without bodies. */
final class ListItems implements Tool {
	/** @param ListItemsHandler $handler Article metadata reader. */
	public function __construct(private ListItemsHandler $handler) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return NewsSchema::definition(
			ListItemsHandler::TOOL,
			NewsMessages::TOOL_LIST_ITEMS_DESCRIPTION,
			[
				'folder_id' => NewsSchema::integer(NewsMessages::PARAM_FOLDER_ID, 1),
				'feed_id' => NewsSchema::integer(NewsMessages::PARAM_FEED_ID, 1),
				'unread' => NewsSchema::boolean(NewsMessages::PARAM_UNREAD),
				'starred' => NewsSchema::boolean(NewsMessages::PARAM_STARRED),
				'limit' => NewsSchema::integer(NewsMessages::PARAM_LIMIT, 1, ListItemsHandler::MAX_LIMIT, ListItemsHandler::DEFAULT_LIMIT),
				'cursor' => ['type' => 'string', 'minLength' => 1, 'maxLength' => NewsCursor::MAX_LENGTH, 'description' => NewsMessages::PARAM_CURSOR],
			],
		);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
