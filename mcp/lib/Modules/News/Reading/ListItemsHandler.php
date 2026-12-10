<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\News\Integration\NewsGateway;
use OCA\Mcp\Modules\News\NewsRefusal;
use OCA\Mcp\Modules\News\Presentation\NewsMessages;
use OCA\Mcp\Modules\News\Presentation\NewsText;
use SplMinHeap;

/** Lists filtered News item metadata in explicit newest-first order (`pubDate desc, id desc`), omitting bodies. */
final class ListItemsHandler {
	public const TOOL = 'news_list_items';
	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT = 100;

	/** @param NewsGateway $gateway Native News V2 gateway. */
	public function __construct(private NewsGateway $gateway) {
	}

	/**
	 * @param array<string, mixed> $arguments Validated folder_id, feed_id, unread, starred, limit, and cursor.
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return array{content: list<array{type:string, text:string}>} Paginated neutralized item metadata without bodies.
	 * @throws NewsRefusal When a requested folder/feed does not exist or News fails unexpectedly.
	 */
	public function handle(array $arguments, string $userId): array {
		$folderId = isset($arguments['folder_id']) ? (int)$arguments['folder_id'] : null;
		$feedId = isset($arguments['feed_id']) ? (int)$arguments['feed_id'] : null;
		$unread = array_key_exists('unread', $arguments) ? (bool)$arguments['unread'] : null;
		$starred = array_key_exists('starred', $arguments) ? (bool)$arguments['starred'] : null;
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$query = hash('sha256', serialize([$userId, $folderId, $feedId, $unread, $starred]));
		$cursor = isset($arguments['cursor']) ? NewsCursor::decode($arguments['cursor'], $query) : null;

		$subscriptions = $this->gateway->foldersAndFeeds($userId);
		$foldersById = array_column($subscriptions['folders'], null, 'id');
		$feedsById = array_column($subscriptions['feeds'], null, 'id');
		if ($folderId !== null && !isset($foldersById[$folderId])) {
			throw NewsRefusal::missingFolder();
		}
		if ($feedId !== null && !isset($feedsById[$feedId])) {
			throw NewsRefusal::missingFeed();
		}

		$window = new SplMinHeap();
		$total = 0;
		$sameFolder = $feedId === null || $folderId === null || $feedsById[$feedId]['folderId'] === $folderId;
		$anchor = $sameFolder ? ($cursor?->anchor ?? $this->gateway->newestItemId($userId)) : null;
		$candidates = $anchor === null ? [] : $this->gateway->items($userId, $anchor, $feedId, $folderId, $unread, $starred);
		foreach ($candidates as $item) {
			$feed = $feedsById[$item['feedId']] ?? null;
			if ($feed === null) {
				continue;
			}
			if ($feedId !== null && $item['feedId'] !== $feedId) {
				continue;
			}
			if ($folderId !== null && $feed['folderId'] !== $folderId) {
				continue;
			}
			if ($unread !== null && $item['unread'] !== $unread) {
				continue;
			}
			if ($starred !== null && $item['starred'] !== $starred) {
				continue;
			}
			$total++;
			$key = [$item['pubDate'] ?? 0, $item['id']];
			if ($cursor !== null && $key >= $cursor->before) {
				continue;
			}
			if ($window->count() === $limit + 1 && $key <= $window->top()[0]) {
				continue;
			}
			$window->insert([$key, $item]);
			if ($window->count() > $limit + 1) {
				$window->extract();
			}
		}

		$nextCursor = null;
		if ($window->count() > $limit) {
			$window->extract();
			$nextCursor = (new NewsCursor($anchor, $window->top()[0]))->encode($query);
		}
		$items = [];
		foreach ($window as [, $item]) {
			$feed = $feedsById[$item['feedId']];
			$items[] = [
				'id' => $item['id'],
				'feedId' => $item['feedId'],
				'feedTitle' => NewsText::label($feed['title']) ?? '',
				'folderId' => $feed['folderId'],
				'title' => NewsText::label($item['title']),
				'author' => NewsText::label($item['author']),
				'pubDate' => NewsText::isoDate($item['pubDate']),
				'url' => NewsText::safeUrl($item['url']),
				'unread' => $item['unread'],
				'starred' => $item['starred'],
			];
		}

		return ToolResult::json([
			'untrustedNewsData' => true,
			'notice' => NewsMessages::UNTRUSTED_NOTICE,
			'order' => 'pubDate desc, id desc',
			'limit' => $limit,
			'total' => $total,
			'nextCursor' => $nextCursor,
			'items' => array_reverse($items),
		]);
	}
}
