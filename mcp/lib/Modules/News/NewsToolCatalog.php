<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Modules\News\Tools\ListFeeds;
use OCA\Mcp\Modules\News\Tools\ListItems;
use OCA\Mcp\Modules\News\Tools\ReadItem;

/** Ordered catalog of read-only News tools. */
final class NewsToolCatalog {
	/** @var list<class-string<Tool>> Tools in tools/list order. */
	public const TOOLS = [
		ListFeeds::class,
		ListItems::class,
		ReadItem::class,
	];

	/** Constant holder only. */
	private function __construct() {
	}
}
