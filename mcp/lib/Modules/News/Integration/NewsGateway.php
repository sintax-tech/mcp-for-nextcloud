<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Integration;

use OCA\Mcp\Modules\News\NewsRefusal;
use OCA\News\Db\ListType;
use OCA\News\Service\ItemServiceV2;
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
	/** The News API hydrates bodies even for metadata reads. Keep at most one small native batch alive. */
	private const ITEM_BATCH = 32;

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
				$normalizedFolders[$id] = [
					'id' => $id,
					'name' => (string)$folder->getName(),
					'parentId' => $parentId === 0 ? null : $parentId,
					'opened' => (bool)$folder->getOpened(),
				];
			}
			$activeFolders = $this->activeFolders($normalizedFolders);
			return [
				'folders' => array_values($activeFolders),
				'feeds' => $this->normalizeFeeds($feeds, $activeFolders),
			];
		} catch (Throwable) {
			throw NewsRefusal::unavailable();
		}
	}

	/**
	 * Reads the highest existing item ID for the owner without loading bodies, independently of mutable filters.
	 *
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return int|null Maximum native ID, or null when the user has no News items.
	 */
	public function newestItemId(string $userId): ?int {
		try {
			$id = (int)$this->container->get(NewsSurface::ITEM_SERVICE)->newest($userId)->getId();
			return $id > 0 ? $id : throw NewsRefusal::unavailable();
		} catch (Throwable $error) {
			if ($error instanceof DoesNotExistException || is_a($error, NewsSurface::NOT_FOUND)) {
				return null;
			}
			throw NewsRefusal::unavailable();
		}
	}

	/**
	 * Streams metadata in native descending ID order. The Reading layer applies publication-date order across batches.
	 *
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @param int $maxId Inclusive anchor from the first page.
	 * @param int|null $feedId Admitted feed, if specified.
	 * @param int|null $folderId Admitted folder, if specified.
	 * @param bool|null $unread Requested unread state, natively applied when true.
	 * @param bool|null $starred Requested starred state, natively applied when the selected query supports it.
	 * @return iterable<array{id:int, feedId:int, title:?string, author:?string, pubDate:?int, url:?string, unread:bool, starred:bool}>
	 * @throws NewsRefusal When the native listing fails or does not advance.
	 */
	public function items(string $userId, int $maxId, ?int $feedId, ?int $folderId, ?bool $unread, ?bool $starred): iterable {
		$beforeId = $maxId === PHP_INT_MAX ? 0 : $maxId + 1;
		try {
			$service = $this->container->get(NewsSurface::ITEM_SERVICE);
			do {
				$batch = $this->nativeBatch($service, $userId, $beforeId, $feedId, $folderId, $unread === true, $starred === true);
				$count = count($batch);
				foreach ($batch as $index => $item) {
					$id = (int)$item->getId();
					if ($id < 1 || ($beforeId !== 0 && $id >= $beforeId)) {
						throw NewsRefusal::unavailable();
					}
					$beforeId = $id;
					$metadata = [
						'id' => $id,
						'feedId' => (int)$item->getFeedId(),
						'title' => $item->getTitle(),
						'author' => $item->getAuthor(),
						'pubDate' => $item->getPubDate(),
						'url' => $item->getUrl(),
						'unread' => (bool)$item->isUnread(),
						'starred' => (bool)$item->isStarred(),
					];
					unset($batch[$index], $item);
					yield $metadata;
				}
				unset($batch);
			} while ($count === self::ITEM_BATCH);
		} catch (Throwable) {
			throw NewsRefusal::unavailable();
		}
	}

	/**
	 * Narrows the native scan with the strongest supported filter. The reader checks any remaining intersection.
	 *
	 * @param ItemServiceV2 $service Native read service.
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @param int $beforeId Exclusive descending native ID, or zero to start.
	 * @param int|null $feedId Admitted feed ID.
	 * @param int|null $folderId Admitted folder ID.
	 * @param bool $hideRead Whether to request unread items only when supported.
	 * @param bool $onlyStarred Whether to request starred items only when supported.
	 * @return array Native item entities ordered by descending ID.
	 */
	private function nativeBatch(ItemServiceV2 $service, string $userId, int $beforeId, ?int $feedId, ?int $folderId, bool $hideRead, bool $onlyStarred): array {
		return match (true) {
			$onlyStarred && $feedId !== null => $service->findAllWithFilters($userId, ListType::STARRED, self::ITEM_BATCH, $beforeId, false, [], $feedId),
			$feedId !== null => $service->findAllInFeedWithFilters($userId, $feedId, self::ITEM_BATCH, $beforeId, $hideRead, false),
			$folderId !== null => $service->findAllInFolderWithFilters($userId, $folderId, self::ITEM_BATCH, $beforeId, $hideRead, false),
			$onlyStarred => $service->findAllWithFilters($userId, ListType::STARRED, self::ITEM_BATCH, $beforeId, false),
			$hideRead => $service->findAllWithFilters($userId, ListType::UNREAD, self::ITEM_BATCH, $beforeId, false),
			default => $service->findAllWithFilters($userId, ListType::ALL_ITEMS, self::ITEM_BATCH, $beforeId, false),
		};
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
		foreach ($this->foldersAndFeeds($userId)['feeds'] as $candidate) {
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
	 * Resolves each ancestry once. A broken chain, including a cycle, is unavailable along its entire path.
	 *
	 * @param array<int, array{id:int, name:string, parentId:?int, opened:bool}> $folders Active folders of one user.
	 * @return array<int, array{id:int, name:string, parentId:?int, opened:bool}> Folders with a path to the root.
	 */
	private function activeFolders(array $folders): array {
		$resolved = [];
		foreach (array_keys($folders) as $id) {
			$path = [];
			$current = $id;
			while ($current !== null && isset($folders[$current]) && !isset($resolved[$current]) && !isset($path[$current])) {
				$path[$current] = true;
				$current = $folders[$current]['parentId'];
			}
			$active = $current === null || ($resolved[$current] ?? false);
			foreach ($path as $member => $_) {
				$resolved[$member] = $active;
			}
		}
		return array_intersect_key($folders, array_filter($resolved));
	}

	/**
	 * @param array<int|string, object> $feeds Raw `OCA\News\Db\Feed` entities.
	 * @param array<int, array> $activeFolders Folders with an active path to the root.
	 * @return list<array{id:int, title:string, url:string, link:?string, folderId:?int, unreadCount:int, ordering:int, pinned:bool, updateErrorCount:int}>
	 */
	private function normalizeFeeds(array $feeds, array $activeFolders): array {
		$out = [];
		foreach ($feeds as $feed) {
			$id = (int)$feed->getId();
			if ($id < 1) {
				continue;
			}
			$folderId = $feed->getFolderId();
			if ($folderId !== null && $folderId !== 0 && !isset($activeFolders[$folderId])) {
				continue;
			}
			$out[] = [
				'id' => $id,
				'title' => (string)($feed->getTitle() ?? ''),
				'url' => (string)$feed->getUrl(),
				'link' => $feed->getLink(),
				'folderId' => $folderId === 0 ? null : $folderId,
				'unreadCount' => max(0, (int)$feed->getUnreadCount()),
				'ordering' => (int)$feed->getOrdering(),
				'pinned' => (bool)$feed->getPinned(),
				'updateErrorCount' => max(0, (int)$feed->getUpdateErrorCount()),
			];
		}
		return $out;
	}
}
