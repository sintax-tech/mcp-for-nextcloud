<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\News\NewsScene;
use OCA\Mcp\Tests\Integration\Support\ScenePolicySetup;
use OCA\News\Db\{Feed, FeedMapperV2, FolderMapperV2, Item, ItemMapperV2};
use OCA\News\Service\FolderServiceV2;
use OCP\App\IAppManager;
use OCP\Server;

require dirname(__DIR__, 2) . '/bootstrap.php';

/** Seeds synthetic Nextcloud News folders, feeds, and items through native V2 classes without outbound HTTP. */
final class NewsSeed {
	/**
	 * Populates an isolated scene for OWNER, OTHER, and DENIED and writes IDs to JSON.
	 *
	 * @param string $out Target scene JSON file inside the container.
	 */
	public static function run(string $out): void {
		Server::get(IAppManager::class)->loadApp('news');
		$folders = Server::get(FolderServiceV2::class);
		$feeds = Server::get(FeedMapperV2::class);
		$items = Server::get(ItemMapperV2::class);

		$tech = $folders->create(NewsScene::OWNER, "Tech\u{202E}Feeds", null);
		$culture = $folders->create(NewsScene::OWNER, 'Culture', null);
		$culture->setOpened(false);
		$folders->update(NewsScene::OWNER, $culture);

		$linuxFeed = self::insertFeed(
			$feeds,
			NewsScene::OWNER,
			'https://example.invalid/linux.xml',
			"Linux \u{202E}Weekly",
			'https://example.invalid/linux',
			(int)$tech->getId(),
			1,
			true,
			0,
			0
		);
		$scienceFeed = self::insertFeed(
			$feeds,
			NewsScene::OWNER,
			'https://example.invalid/science.xml',
			'Science Daily',
			'javascript:alert(1)',
			null,
			2,
			false,
			2,
			0
		);
		$deletedFeed = self::insertFeed(
			$feeds,
			NewsScene::OWNER,
			'https://example.invalid/deleted.xml',
			'Deleted Feed',
			'https://example.invalid/deleted',
			null,
			3,
			false,
			0,
			1700000000
		);

		$itemA = self::insertItem(
			$items,
			(int)$linuxFeed->getId(),
			'guid-owner-a',
			"Kernel\n\t\u{202E}Notes",
			"Alice\u{202E}Dev",
			1700000100,
			'https://example.invalid/articles/a',
			"<script>alert(1)</script><p>Hello <b>world</b><br>Line two\u{202E}safe</p>",
			true,
			false
		);
		$itemB = self::insertItem(
			$items,
			(int)$linuxFeed->getId(),
			'guid-owner-b',
			'Long Article',
			'Bob',
			1700000200,
			'https://example.invalid/articles/b',
			'<p>' . str_repeat('a', 500) . '</p>',
			false,
			true
		);
		$itemC = self::insertItem(
			$items,
			(int)$scienceFeed->getId(),
			'guid-owner-c',
			'Physics &amp; Math',
			null,
			1700000300,
			'javascript:evil()',
			'<p>Alpha &amp; Omega</p>',
			true,
			true
		);
		$deletedItem = self::insertItem(
			$items,
			(int)$deletedFeed->getId(),
			'guid-owner-deleted',
			'Deleted Feed Item',
			'Ghost',
			1700000400,
			'https://example.invalid/articles/deleted',
			'<p>Should stay hidden</p>',
			true,
			false
		);

		// Keep feeds live and remove only the parent folder, as can happen before News purges deleted rows.
		$removed = $folders->create(NewsScene::OWNER, 'Deleted Folder', null);
		$child = $folders->create(NewsScene::OWNER, 'Child of Deleted Folder', (int)$removed->getId());
		$removedFolders = ['removed_folder' => (int)$removed->getId(), 'removed_ancestor' => (int)$child->getId()];
		$removedFeeds = $removedItems = [];
		foreach ($removedFolders as $key => $folderId) {
			$url = 'https://example.invalid/' . $key;
			$feed = self::insertFeed($feeds, NewsScene::OWNER, $url, $key, $url, $folderId, 4, false, 0, 0);
			$removedFeeds[$key] = (int)$feed->getId();
			$article = self::insertItem($items, $removedFeeds[$key], 'guid-' . $key, 'Hidden', null,
				1700000600, $url, '<p>Hidden ancestry</p>', true, true);
			$removedItems[$key] = (int)$article->getId();
		}
		$removed->setDeletedAt(time());
		Server::get(FolderMapperV2::class)->update($removed);

		$otherFolder = $folders->create(NewsScene::OTHER, 'Other Folder', null);
		$otherFeed = self::insertFeed(
			$feeds,
			NewsScene::OTHER,
			'https://example.invalid/other.xml',
			'Other Private Feed',
			'https://example.invalid/other',
			(int)$otherFolder->getId(),
			0,
			false,
			0,
			0
		);
		$otherItem = self::insertItem(
			$items,
			(int)$otherFeed->getId(),
			'guid-other-secret',
			'Other Secret Item',
			'Other Author',
			1700000500,
			'https://example.invalid/articles/other',
			'<p>Private to other user</p>',
			true,
			true
		);

		$policy = Server::get(GrantPolicy::class);
		ScenePolicySetup::actors($policy, [NewsScene::OWNER, NewsScene::OTHER], 'news');
		ScenePolicySetup::actors($policy, [NewsScene::DENIED], null);

		$scene = [
			'folders' => [
				'tech' => (int)$tech->getId(),
				'culture' => (int)$culture->getId(),
				'other' => (int)$otherFolder->getId(),
				...$removedFolders,
			],
			'feeds' => [
				'linux' => (int)$linuxFeed->getId(),
				'science' => (int)$scienceFeed->getId(),
				'deleted' => (int)$deletedFeed->getId(),
				'other' => (int)$otherFeed->getId(),
				...$removedFeeds,
			],
			'items' => [
				'a' => (int)$itemA->getId(),
				'b' => (int)$itemB->getId(),
				'c' => (int)$itemC->getId(),
				'deleted' => (int)$deletedItem->getId(),
				'other' => (int)$otherItem->getId(),
				...$removedItems,
			],
		];
		file_put_contents($out, json_encode($scene, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
		echo 'Synthetic News scene created through native V2 entities' . PHP_EOL;
	}

	private static function insertFeed(
		FeedMapperV2 $feeds,
		string $userId,
		string $url,
		string $title,
		string $link,
		?int $folderId,
		int $ordering,
		bool $pinned,
		int $updateErrorCount,
		int $deletedAt,
	): Feed {
		$feed = (new Feed())
			->setUserId($userId)
			->setUrl($url)
			->setUrlHash(md5($url))
			->setTitle($title)
			->setLink($link)
			->setFolderId($folderId)
			->setOrdering($ordering)
			->setPinned($pinned)
			->setUpdateErrorCount($updateErrorCount)
			->setDeletedAt($deletedAt)
			->setAdded(1700000000);
		/** @var Feed $inserted */
		$inserted = $feeds->insert($feed);
		return $inserted;
	}

	private static function insertItem(
		ItemMapperV2 $items,
		int $feedId,
		string $guid,
		string $title,
		?string $author,
		int $pubDate,
		string $url,
		string $body,
		bool $unread,
		bool $starred,
	): Item {
		$item = (new Item())
			->setFeedId($feedId)
			->setGuid($guid)
			->setGuidHash(md5($guid))
			->setTitle($title)
			->setAuthor($author)
			->setPubDate($pubDate)
			->setUrl($url)
			->setBody($body)
			->setUnread($unread)
			->setStarred($starred);
		/** @var Item $inserted */
		$inserted = $items->insert($item);
		return $inserted;
	}
}

try {
	NewsSeed::run($argv[1]);
} catch (\Throwable $error) {
	fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
	exit(1);
}
