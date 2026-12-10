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

/** Lists the user's News folders and feeds with unread counts and neutralized external labels. */
final class ListFeedsHandler {
	public const TOOL = 'news_list_feeds';

	/** @param NewsGateway $gateway Native News V2 gateway. */
	public function __construct(private NewsGateway $gateway) {
	}

	/**
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return array{content: list<array{type:string, text:string}>} Neutralized folders and feeds.
	 * @throws NewsRefusal When News fails unexpectedly.
	 */
	public function handle(string $userId): array {
		$raw = $this->gateway->foldersAndFeeds($userId);
		$folderUnread = [];
		$totalUnread = 0;
		$feeds = [];
		foreach ($raw['feeds'] as $feed) {
			$totalUnread += $feed['unreadCount'];
			if ($feed['folderId'] !== null) {
				$folderUnread[$feed['folderId']] = ($folderUnread[$feed['folderId']] ?? 0) + $feed['unreadCount'];
			}
			$feeds[] = [
				'id' => $feed['id'],
				'title' => NewsText::label($feed['title']) ?? '',
				'url' => NewsText::safeUrl($feed['url']),
				'link' => NewsText::safeUrl($feed['link']),
				'folderId' => $feed['folderId'],
				'unreadCount' => $feed['unreadCount'],
				'pinned' => $feed['pinned'],
				'ordering' => $feed['ordering'],
				'updateErrorCount' => $feed['updateErrorCount'],
			];
		}
		usort($feeds, static fn (array $a, array $b): int =>
			[$b['pinned'], $a['ordering'], mb_strtolower($a['title'], 'UTF-8'), $a['id']]
			<=> [$a['pinned'], $b['ordering'], mb_strtolower($b['title'], 'UTF-8'), $b['id']]);
		$folders = [];
		foreach ($raw['folders'] as $folder) {
			$folders[] = [
				'id' => $folder['id'],
				'name' => NewsText::label($folder['name']) ?? '',
				'parentId' => $folder['parentId'],
				'opened' => $folder['opened'],
				'unreadCount' => $folderUnread[$folder['id']] ?? 0,
			];
		}
		usort($folders, static fn (array $a, array $b): int =>
			[mb_strtolower($a['name'], 'UTF-8'), $a['id']] <=> [mb_strtolower($b['name'], 'UTF-8'), $b['id']]);
		return ToolResult::json([
			'untrustedNewsData' => true,
			'notice' => NewsMessages::UNTRUSTED_NOTICE,
			'totalUnread' => $totalUnread,
			'folders' => $folders,
			'feeds' => $feeds,
		]);
	}
}
