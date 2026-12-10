<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * Native Nextcloud News test doubles matching the exact public signatures proved on News 28.7.0 (NC 34) and
 * News 29.0.0 (NC 35), loaded explicitly by unit tests without touching Nextcloud's container.
 */

namespace OCA\News\Service\Exceptions {
	if (!class_exists(ServiceNotFoundException::class, false)) {
		/** Native News entity-not-found exception. */
		class ServiceNotFoundException extends \Exception {
		}
	}

	if (!class_exists(ServiceConflictException::class, false)) {
		/** Native News conflict exception. */
		class ServiceConflictException extends \Exception {
		}
	}
}

namespace OCA\News\Db {
	if (!class_exists(ListType::class, false)) {
		/** Native list filters used by the News V2 service. */
		class ListType {
			public const STARRED = 2;
			public const ALL_ITEMS = 3;
			public const UNREAD = 6;
		}
	}
	use OCP\AppFramework\Db\Entity;

	if (!class_exists(Folder::class, false)) {
		/** Native News folder entity double. */
		class Folder extends Entity {
			protected string $name = '';
			protected ?int $parentId = null;
			protected bool $opened = false;

			/** @param array<string, mixed> $data Initial entity fields. */
			public function __construct(array $data = []) {
				if (isset($data['id'])) {
					$this->setId((int)$data['id']);
				}
				$this->name = (string)($data['name'] ?? '');
				$this->parentId = isset($data['parentId']) ? (int)$data['parentId'] : null;
				$this->opened = (bool)($data['opened'] ?? false);
			}

			/** @return string Folder name. */
			public function getName(): string {
				return $this->name;
			}

			/** @return int|null Parent folder ID or null. */
			public function getParentId(): ?int {
				return $this->parentId;
			}

			/** @return bool Whether the folder is expanded in UI. */
			public function getOpened(): bool {
				return $this->opened;
			}
		}
	}

	if (!class_exists(Feed::class, false)) {
		/** Native News feed entity double. */
		class Feed extends Entity {
			protected ?string $title = null;
			protected string $url = '';
			protected ?string $link = null;
			protected ?int $folderId = null;
			protected int $unreadCount = 0;
			protected int $ordering = 0;
			protected bool $pinned = false;
			protected int $updateErrorCount = 0;

			/** @param array<string, mixed> $data Initial entity fields. */
			public function __construct(array $data = []) {
				if (isset($data['id'])) {
					$this->setId((int)$data['id']);
				}
				$this->title = $data['title'] ?? null;
				$this->url = (string)($data['url'] ?? '');
				$this->link = $data['link'] ?? null;
				$this->folderId = isset($data['folderId']) ? (int)$data['folderId'] : null;
				$this->unreadCount = (int)($data['unreadCount'] ?? 0);
				$this->ordering = (int)($data['ordering'] ?? 0);
				$this->pinned = (bool)($data['pinned'] ?? false);
				$this->updateErrorCount = (int)($data['updateErrorCount'] ?? 0);
			}

			/** @return string|null Feed title. */
			public function getTitle(): ?string {
				return $this->title;
			}

			/** @return string Feed XML URL. */
			public function getUrl(): string {
				return $this->url;
			}

			/** @return string|null Website link. */
			public function getLink(): ?string {
				return $this->link;
			}

			/** @return int|null Parent folder ID or null. */
			public function getFolderId(): ?int {
				return $this->folderId;
			}

			/** @return int Unread count. */
			public function getUnreadCount(): int {
				return $this->unreadCount;
			}

			/** @return int Feed sort order. */
			public function getOrdering(): int {
				return $this->ordering;
			}

			/** @return bool Whether feed is pinned. */
			public function getPinned(): bool {
				return $this->pinned;
			}

			/** @return int Consecutive fetch error count. */
			public function getUpdateErrorCount(): int {
				return $this->updateErrorCount;
			}
		}
	}

	if (!class_exists(Item::class, false)) {
		/** Native News item entity double. */
		class Item extends Entity {
			protected int $feedId = 0;
			protected ?string $title = null;
			protected ?string $author = null;
			protected ?int $pubDate = null;
			protected ?string $url = null;
			protected ?string $body = null;
			protected ?string $searchIndex = null;
			protected bool $unread = false;
			protected bool $starred = false;

			/** @param array<string, mixed> $data Initial entity fields. */
			public function __construct(array $data = []) {
				if (isset($data['id'])) {
					$this->setId((int)$data['id']);
				}
				$this->feedId = (int)($data['feedId'] ?? 0);
				$this->title = $data['title'] ?? null;
				$this->author = $data['author'] ?? null;
				$this->pubDate = isset($data['pubDate']) ? (int)$data['pubDate'] : null;
				$this->url = $data['url'] ?? null;
				$this->body = $data['body'] ?? null;
				$this->searchIndex = $data['searchIndex'] ?? null;
				$this->unread = (bool)($data['unread'] ?? false);
				$this->starred = (bool)($data['starred'] ?? false);
			}

			/** @return int Owning feed ID. */
			public function getFeedId(): int {
				return $this->feedId;
			}

			/** @return string|null Article title. */
			public function getTitle(): ?string {
				return $this->title;
			}

			/** @return string|null Article author. */
			public function getAuthor(): ?string {
				return $this->author;
			}

			/** @return int|null Unix publication timestamp. */
			public function getPubDate(): ?int {
				return $this->pubDate;
			}

			/** @return string|null Article link. */
			public function getUrl(): ?string {
				return $this->url;
			}

			/** @return string|null Raw article HTML body. */
			public function getBody(): ?string {
				return $this->body;
			}

			/** @return bool Whether item is unread. */
			public function isUnread(): bool {
				return $this->unread;
			}

			/** @return bool Whether item is starred. */
			public function isStarred(): bool {
				return $this->starred;
			}
		}
	}
}

namespace OCA\News\Service {
	use OCA\News\Db\Feed;
	use OCA\News\Db\Folder;
	use OCA\News\Db\Item;
	use OCA\News\Db\ListType;
	use OCA\News\Service\Exceptions\ServiceNotFoundException;
	use OCP\AppFramework\Db\Entity;

	if (!class_exists(FolderServiceV2::class, false)) {
		/** Native News folder service double. */
		class FolderServiceV2 {
			/** @param array<string, list<Folder>> $byUser Folders keyed by user UID. */
			public function __construct(private array $byUser = []) {
			}

			/**
			 * @param string $userId Owner UID.
			 * @param array<string, mixed> $params Optional filter parameters.
			 * @return list<Folder>
			 */
			public function findAllForUser(string $userId, array $params = []): array {
				return $this->byUser[$userId] ?? [];
			}
		}
	}

	if (!class_exists(FeedServiceV2::class, false)) {
		/** Native News feed service double. */
		class FeedServiceV2 {
			/** @param array<string, list<Feed>> $byUser Feeds keyed by user UID. */
			public function __construct(private array $byUser = []) {
			}

			/**
			 * @param string $userId Owner UID.
			 * @param array<string, mixed> $params Optional filter parameters.
			 * @return list<Feed>
			 */
			public function findAllForUser(string $userId, array $params = []): array {
				return $this->byUser[$userId] ?? [];
			}
		}
	}

	if (!class_exists(ItemServiceV2::class, false)) {
		/** Native News item service double. */
		class ItemServiceV2 {
			/** @param array<string, list<Item>> $byUser Items per owner. @param array<int,?int> $foldersByFeed Folder IDs per feed. */
			public function __construct(private array $byUser = [], private array $foldersByFeed = []) {
			}

			/**
			 * @param string $userId Owner UID.
			 * @param int $type Native article filter.
			 * @param int $limit Maximum number of rows.
			 * @param int $offset Exclusive native ID boundary (zero starts pagination).
			 * @param bool $oldestFirst Native ordering direction.
			 * @param list<string> $search Search terms.
			 * @param int $id Native feed filter.
			 * @return list<Item>
			 */
			public function findAllWithFilters(string $userId, int $type, int $limit, int $offset, bool $oldestFirst, array $search = [], int $id = 0): array {
				return $this->page($userId, $limit, $offset, static fn (Item $item): bool => match ($type) {
					ListType::STARRED => $item->isStarred() && ($id === 0 || $item->getFeedId() === $id),
					ListType::UNREAD => $item->isUnread(),
					default => true,
				});
			}

			/** @return list<Item> Native feed page. */
			public function findAllInFeedWithFilters(string $userId, int $feedId, int $limit, int $offset, bool $hideRead, bool $oldestFirst, array $search = []): array {
				return $this->page($userId, $limit, $offset, static fn (Item $item): bool =>
					$item->getFeedId() === $feedId && (!$hideRead || $item->isUnread()));
			}

			/** @return list<Item> Native folder page. */
			public function findAllInFolderWithFilters(string $userId, ?int $folderId, int $limit, int $offset, bool $hideRead, bool $oldestFirst, array $search = []): array {
				return $this->page($userId, $limit, $offset, fn (Item $item): bool =>
					($this->foldersByFeed[$item->getFeedId()] ?? null) === $folderId && (!$hideRead || $item->isUnread()));
			}

			/** @return Entity Native read of the highest article ID for one owner. */
			public function newest(string $userId): Entity {
				return $this->page($userId, 1, 0, static fn (): bool => true)[0] ?? throw new ServiceNotFoundException('Item not found');
			}

			/** @param callable(Item): bool $matches Filter supported by the selected native call. @return list<Item> */
			private function page(string $userId, int $limit, int $offset, callable $matches): array {
				$rows = array_filter($this->byUser[$userId] ?? [], static fn (Item $item) =>
					($offset === 0 || $item->getId() < $offset) && $matches($item));
				usort($rows, static fn (Item $a, Item $b): int => $b->getId() <=> $a->getId());
				return array_slice($rows, 0, $limit);
			}

			/** @param list<Item> $items Updated fixture collection for the user. */
			public function setItems(string $userId, array $items): void {
				$this->byUser[$userId] = $items;
			}

			/**
			 * @param string $userId Owner UID.
			 * @param int $id Item ID.
			 * @return Entity
			 * @throws ServiceNotFoundException When the user does not own the item.
			 */
			public function find(string $userId, int $id): Entity {
				foreach ($this->byUser[$userId] ?? [] as $item) {
					if ((int)$item->getId() === $id) {
						return $item;
					}
				}
				throw new ServiceNotFoundException('Item not found');
			}
		}
	}
}
