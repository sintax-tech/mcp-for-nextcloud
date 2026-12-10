<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Compat;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Modules\News\NewsToolCatalog;
use OCA\Mcp\Modules\News\Tools\{ListFeeds, ListItems, ReadItem};
use PHPUnit\Framework\TestCase;

/** The 1.7.0 News read-only addition introduces an opt-in denied-by-default grant and three read tools. */
final class NewsCatalogTest extends TestCase {
	/** @return void Approved News grant, denied read default, and read-only tool schemas. */
	public function testApprovedNewsReadOnlyCatalog(): void {
		self::assertSame(['read'], GrantCatalog::CATALOG['news']);
		self::assertContains('news', GrantPolicy::DENIED_READS);
		self::assertFalse(GrantPolicy::defaultGranted('news', 'read'));
		self::assertSame([ListFeeds::class, ListItems::class, ReadItem::class], NewsToolCatalog::TOOLS);

		foreach (NewsToolCatalog::TOOLS as $toolClass) {
			$definition = $toolClass::definition();
			self::assertSame('news', $definition->module);
			self::assertSame('read', $definition->operation);
			self::assertSame('news', $definition->app);
			self::assertSame(['news.native'], $definition->requires);
			self::assertFalse(WriteGate::isWrite($definition->toArray()));
		}

		self::assertSame([], array_keys((array)ListFeeds::definition()->inputSchema['properties']));
		self::assertSame(
			['folder_id', 'feed_id', 'unread', 'starred', 'limit', 'offset'],
			array_keys(ListItems::definition()->inputSchema['properties']),
		);
		self::assertSame(
			['item_id', 'max_chars'],
			array_keys(ReadItem::definition()->inputSchema['properties']),
		);
		self::assertSame(['item_id'], ReadItem::definition()->inputSchema['required']);
	}
}
