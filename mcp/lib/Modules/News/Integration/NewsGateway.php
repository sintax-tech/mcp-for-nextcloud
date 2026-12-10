<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Integration;

use OCA\Mcp\Modules\News\NewsRefusal;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Isolates all calls into Nextcloud News internal V2 services (`OCA\News\*`).
 *
 * Services are resolved lazily from the container only when an admitted News tool runs, never during app boot or
 * tool discovery. All native entities are converted into plain arrays before leaving Integration.
 */
final class NewsGateway {
	/** @param ContainerInterface $container Nextcloud app container for lazy News service lookup. */
	public function __construct(private ContainerInterface $container) {
	}

	/**
	 * Reads all active folders and feeds owned by the authenticated user.
	 *
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return array{folders:list<array{id:int, name:string, parentId:?int, opened:bool}>, feeds:list<array{id:int, title:string, url:string, link:?string, folderId:?int, unreadCount:int, ordering:int, pinned:bool, updateErrorCount:int}>}
	 * @throws NewsRefusal When native News services fail unexpectedly.
	 */
	public function foldersAndFeeds(string $userId): array {
		try {
			$folders = $this->container->get(NewsSurface::FOLDER_SERVICE)->findAllForUser($userId);
			$feeds = $this->container->get(NewsSurface::FEED_SERVICE)->findAllForUser($userId);
			$normalizedFolders = [];
			foreach ($folders as $folder) {
				$id = (int)$folder->getId();
				if ($id < 1) {
					continue;
				}
				$parentId = $folder->getParentId();
				$normalizedFolders[] = [
					'id' => $id,
					'name' => (string)$folder->getName(),
					'parentId' => $parentId !== null && $parentId > 0 ? $parentId : null,
					'opened' => (bool)$folder->getOpened(),
				];
			}
			return [
				'folders' => $normalizedFolders,
				'feeds' => $this->normalizeFeeds($feeds),
			];
		} catch (Throwable) {
			throw NewsRefusal::unavailable();
		}
	}

	/**
	 * Reads article metadata (without body content) from active feeds owned by the user.
	 *
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return list<array{id:int, feedId:int, title:?string, author:?string, pubDate:?int, url:?string, unread:bool, starred:bool}>
	 * @throws NewsRefusal When native News services fail unexpectedly.
	 */
	public function items(string $userId): array {
		try {
			$rows = $this->container->get(NewsSurface::ITEM_SERVICE)->findAllForUser($userId);
			$out = [];
			foreach ($rows as $item) {
				$id = (int)$item->getId();
				if ($id < 1) {
					continue;
				}
				$out[] = [
					'id' => $id,
					'feedId' => (int)$item->getFeedId(),
					'title' => $item->getTitle(),
					'author' => $item->getAuthor(),
					'pubDate' => $item->getPubDate(),
					'url' => $item->getUrl(),
					'unread' => (bool)$item->isUnread(),
					'starred' => (bool)$item->isStarred(),
				];
			}
			return $out;
		} catch (Throwable) {
			throw NewsRefusal::unavailable();
		}
	}

	/**
	 * Reads a single article owned by the user, verifying its parent feed is active.
	 *
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @param int $itemId Article ID.
	 * @return array{id:int, feedId:int, feedTitle:string, folderId:?int, title:?string, author:?string, pubDate:?int, url:?string, unread:bool, starred:bool, body:?string}
	 * @throws NewsRefusal When the article or its feed does not exist for the user, or News fails.
	 */
	public function readItem(string $userId, int $itemId): array {
		try {
			$item = $this->container->get(NewsSurface::ITEM_SERVICE)->find($userId, $itemId);
			$feeds = $this->normalizeFeeds($this->container->get(NewsSurface::FEED_SERVICE)->findAllForUser($userId));
		} catch (DoesNotExistException) {
			throw NewsRefusal::missingItem();
		} catch (Throwable $e) {
			if (is_a($e, NewsSurface::NOT_FOUND) || is_a($e, NewsSurface::CONFLICT)) {
				throw NewsRefusal::missingItem();
			}
			throw NewsRefusal::unavailable();
		}
		$id = (int)$item->getId();
		$feedId = (int)$item->getFeedId();
		$feed = null;
		foreach ($feeds as $candidate) {
			if ($candidate['id'] === $feedId) {
				$feed = $candidate;
				break;
			}
		}
		if ($id < 1 || $feed === null) {
			throw NewsRefusal::missingItem();
		}
		return [
			'id' => $id,
			'feedId' => $feedId,
			'feedTitle' => $feed['title'],
			'folderId' => $feed['folderId'],
			'title' => $item->getTitle(),
			'author' => $item->getAuthor(),
			'pubDate' => $item->getPubDate(),
			'url' => $item->getUrl(),
			'unread' => (bool)$item->isUnread(),
			'starred' => (bool)$item->isStarred(),
			'body' => $item->getBody(),
		];
	}

	/**
	 * @param array<int|string, object> $feeds Raw `OCA\News\Db\Feed` entities.
	 * @return list<array{id:int, title:string, url:string, link:?string, folderId:?int, unreadCount:int, ordering:int, pinned:bool, updateErrorCount:int}>
	 */
	private function normalizeFeeds(array $feeds): array {
		$out = [];
		foreach ($feeds as $feed) {
			$id = (int)$feed->getId();
			if ($id < 1) {
				continue;
			}
			$folderId = $feed->getFolderId();
			$out[] = [
				'id' => $id,
				'title' => (string)($feed->getTitle() ?? ''),
				'url' => (string)$feed->getUrl(),
				'link' => $feed->getLink(),
				'folderId' => $folderId !== null && $folderId > 0 ? $folderId : null,
				'unreadCount' => max(0, (int)$feed->getUnreadCount()),
				'ordering' => (int)$feed->getOrdering(),
				'pinned' => (bool)$feed->getPinned(),
				'updateErrorCount' => max(0, (int)$feed->getUpdateErrorCount()),
			];
		}
		return $out;
	}
}
