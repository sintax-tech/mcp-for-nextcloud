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
use OCA\Mcp\Modules\News\Presentation\NewsText;
use OCA\Mcp\Modules\News\Reading\ReadItemHandler;

/** Publishes `news_read_item`: single article metadata and neutralized plain-text body. */
final class ReadItem implements Tool {
	/** @param ReadItemHandler $handler Single article reader. */
	public function __construct(private ReadItemHandler $handler) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return NewsSchema::definition(
			ReadItemHandler::TOOL,
			NewsMessages::TOOL_READ_ITEM_DESCRIPTION,
			[
				'item_id' => NewsSchema::integer(NewsMessages::PARAM_ITEM_ID, 1),
				'max_chars' => NewsSchema::integer(NewsMessages::PARAM_MAX_CHARS, 1, NewsText::MAX_CHARS, NewsText::MAX_CHARS),
			],
			['item_id'],
		);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
