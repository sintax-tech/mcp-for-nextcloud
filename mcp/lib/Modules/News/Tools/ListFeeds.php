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
use OCA\Mcp\Modules\News\Reading\ListFeedsHandler;

/** Publishes `news_list_feeds`: folders and feeds with unread counts. */
final class ListFeeds implements Tool {
	/** @param ListFeedsHandler $handler Folder and feed reader. */
	public function __construct(private ListFeedsHandler $handler) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return NewsSchema::definition(
			ListFeedsHandler::TOOL,
			NewsMessages::TOOL_LIST_FEEDS_DESCRIPTION,
			[],
		);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($context->userId);
	}
}
