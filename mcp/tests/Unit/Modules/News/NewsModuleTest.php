<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\News;

use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\News\Integration\NewsCapabilities;
use OCA\Mcp\Modules\News\Integration\NewsGateway;
use OCA\Mcp\Modules\News\Integration\NewsSurface;
use OCA\Mcp\Modules\News\NewsModule;
use OCA\Mcp\Modules\News\NewsRefusal;
use OCA\Mcp\Modules\News\NewsRegistration;
use OCA\Mcp\Modules\News\Reading\ListFeedsHandler;
use OCA\Mcp\Modules\News\Reading\ListItemsHandler;
use OCA\Mcp\Modules\News\Reading\ReadItemHandler;
use OCA\Mcp\Modules\News\Tools\ListFeeds;
use OCA\Mcp\Modules\News\Tools\ListItems;
use OCA\Mcp\Modules\News\Tools\ReadItem;
use OCA\News\Db\Feed;
use OCA\News\Db\Folder;
use OCA\News\Db\Item;
use OCA\News\Service\Exceptions\ServiceConflictException;
use OCA\News\Service\FeedServiceV2;
use OCA\News\Service\FolderServiceV2;
use OCA\News\Service\ItemServiceV2;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

require_once __DIR__ . '/NewsNativeStubs.php';

/** Exercises the News module catalog, lazy discovery, filtering, explicit sorting, pagination, and refusals. */
final class NewsModuleTest extends TestCase {
	/** @return void Catalog exposes three read-only News tools without touching container services. */
	public function testDefinitionsAndGuideNotesAreReadOnlyAndLazy(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$module = $this->buildModule($container);

		$definitions = $module->definitions();
		self::assertSame(['news_list_feeds', 'news_list_items', 'news_read_item'], array_column($definitions, 'name'));
		self::assertSame(NewsRegistration::class, NewsModule::registration());

		foreach ($definitions as $definition) {
			self::assertSame('news', $definition['module']);
			self::assertSame('read', $definition['operation']);
			self::assertSame('news', $definition['app']);
			self::assertSame([NewsCapabilities::KEY], $definition['requires']);
			self::assertFalse(WriteGate::isWrite($definition));
			self::assertFalse($definition['inputSchema']['additionalProperties']);
		}

		$listProps = $definitions[1]['inputSchema']['properties'];
		self::assertSame(50, $listProps['limit']['default']);
		self::assertSame(100, $listProps['limit']['maximum']);
		self::assertSame('string', $listProps['cursor']['type']);
		self::assertArrayNotHasKey('offset', $listProps);

		$readSchema = $definitions[2]['inputSchema'];
		self::assertSame(['item_id'], $readSchema['required']);
		self::assertSame(100_000, $readSchema['properties']['max_chars']['default']);

		$notes = $module->guideNotes();
		self::assertCount(3, $notes);
		self::assertStringContainsString('news.read', $notes[0]);
		self::assertStringContainsString('pubDate desc, id desc', $notes[1]);
		self::assertStringContainsString('untrusted data', $notes[2]);
	}

	/** @return void Feeds and folders are explicitly sorted, unread totals aggregated, and unsafe URLs/bidi removed. */
	public function testListFeedsSortsNeutralizesAndTotalsUnread(): void {
		$folders = [
			new Folder(['id' => 0, 'name' => 'Ignored', 'parentId' => null, 'opened' => false]),
			new Folder(['id' => 2, 'name' => "Zulu\u{202E}", 'parentId' => null, 'opened' => true]),
			new Folder(['id' => 1, 'name' => 'alpha', 'parentId' => 2, 'opened' => false]),
		];
		$feeds = [
			new Feed(['id' => 11, 'title' => 'Beta', 'url' => 'https://b.example/rss', 'link' => 'javascript:evil()', 'folderId' => 1, 'unreadCount' => 4, 'ordering' => 1, 'pinned' => false, 'updateErrorCount' => 0]),
			new Feed(['id' => 12, 'title' => "Alpha\u{202E}", 'url' => 'http://a.example/feed', 'link' => 'https://a.example', 'folderId' => 1, 'unreadCount' => 3, 'ordering' => 1, 'pinned' => false, 'updateErrorCount' => 2]),
			new Feed(['id' => 10, 'title' => 'Pinned First', 'url' => 'https://p.example/atom', 'link' => null, 'folderId' => 2, 'unreadCount' => 5, 'ordering' => 99, 'pinned' => true, 'updateErrorCount' => 0]),
		];
		$module = $this->moduleFor('alice', $folders, $feeds, []);

		$payload = $this->decode($module->call('news_list_feeds', [], 'alice'));
		self::assertTrue($payload['untrustedNewsData']);
		self::assertSame(12, $payload['totalUnread']);
		self::assertSame([1, 2], array_column($payload['folders'], 'id'));
		self::assertSame('alpha', $payload['folders'][0]['name']);
		self::assertSame('Zulu�', $payload['folders'][1]['name']);
		self::assertSame(7, $payload['folders'][0]['unreadCount']);
		self::assertSame(5, $payload['folders'][1]['unreadCount']);

		self::assertSame([10, 12, 11], array_column($payload['feeds'], 'id'));
		self::assertSame('Alpha�', $payload['feeds'][1]['title']);
		self::assertNull($payload['feeds'][2]['link']);
	}

	/** @return void Items filter accurately, enforce explicit pubDate desc / id desc order, page, and omit body. */
	public function testListItemsFiltersSortsPaginatesAndOmitsBodies(): void {
		$folders = [
			new Folder(['id' => 1, 'name' => 'Tech', 'parentId' => null, 'opened' => true]),
			new Folder(['id' => 2, 'name' => 'News', 'parentId' => null, 'opened' => false]),
		];
		$feeds = [
			new Feed(['id' => 10, 'title' => 'Feed A', 'url' => 'https://a.example/rss', 'folderId' => 1]),
			new Feed(['id' => 20, 'title' => 'Feed B', 'url' => 'https://b.example/rss', 'folderId' => 2]),
		];
		$items = [
			new Item(['id' => 101, 'feedId' => 10, 'title' => 'Oldest', 'author' => 'Ann', 'pubDate' => 1000, 'url' => 'https://a.example/1', 'body' => 'SECRET BODY 1', 'unread' => true, 'starred' => false]),
			new Item(['id' => 102, 'feedId' => 10, 'title' => 'Tie Low', 'author' => 'Bob', 'pubDate' => 2000, 'url' => 'javascript:bad()', 'body' => 'SECRET BODY 2', 'unread' => false, 'starred' => true]),
			new Item(['id' => 103, 'feedId' => 10, 'title' => "Tie High\u{202E}", 'author' => null, 'pubDate' => 2000, 'url' => 'https://a.example/3', 'body' => 'SECRET BODY 3', 'unread' => true, 'starred' => true]),
			new Item(['id' => 104, 'feedId' => 20, 'title' => 'Other Folder', 'author' => 'Caro', 'pubDate' => 3000, 'url' => 'https://b.example/4', 'body' => 'SECRET BODY 4', 'unread' => true, 'starred' => false]),
			new Item(['id' => 105, 'feedId' => 999, 'title' => 'Deleted Feed Item', 'pubDate' => 4000, 'body' => 'ORPHAN', 'unread' => true, 'starred' => true]),
		];
		$module = $this->moduleFor('alice', $folders, $feeds, $items);

		$page1 = $this->decode($module->call('news_list_items', ['limit' => 2], 'alice'));
		self::assertSame('pubDate desc, id desc', $page1['order']);
		self::assertSame(4, $page1['total']);
		self::assertIsString($page1['nextCursor']);
		self::assertSame([104, 103], array_column($page1['items'], 'id'));
		foreach ($page1['items'] as $item) {
			self::assertArrayNotHasKey('body', $item);
		}
		self::assertSame('Tie High�', $page1['items'][1]['title']);

		$page2 = $this->decode($module->call('news_list_items', ['limit' => 2, 'cursor' => $page1['nextCursor']], 'alice'));
		self::assertSame([102, 101], array_column($page2['items'], 'id'));
		self::assertNull($page2['nextCursor']);
		self::assertNull($page2['items'][0]['url']);

		$folderFiltered = $this->decode($module->call('news_list_items', ['folder_id' => 1, 'unread' => true], 'alice'));
		self::assertSame([103, 101], array_column($folderFiltered['items'], 'id'));

		$readStarred = $this->decode($module->call('news_list_items', ['feed_id' => 10, 'unread' => false, 'starred' => true], 'alice'));
		self::assertSame([102], array_column($readStarred['items'], 'id'));
	}

	/** @return void Missing and inactive ancestry are refused uniformly for folders, feeds and articles. */
	public function testMissingAndInactiveFoldersAreExcludedFromEveryRead(): void {
		$folders = [
			new Folder(['id' => 2, 'name' => 'Orphan', 'parentId' => 99]),
			new Folder(['id' => 3, 'name' => 'Cycle', 'parentId' => 4]),
			new Folder(['id' => 4, 'name' => 'Cycle', 'parentId' => 3]),
		];
		$feeds = [
			new Feed(['id' => 10, 'title' => 'Root', 'url' => 'https://a.example/rss', 'folderId' => 0]),
			new Feed(['id' => 11, 'title' => 'Deleted folder', 'url' => 'https://a.example/rss', 'folderId' => 99]),
			new Feed(['id' => 12, 'title' => 'Deleted ancestor', 'url' => 'https://a.example/rss', 'folderId' => 2]),
			new Feed(['id' => 13, 'title' => 'Cyclic ancestor', 'url' => 'https://a.example/rss', 'folderId' => 4]),
		];
		$items = [new Item(['id' => 11, 'feedId' => 11]), new Item(['id' => 12, 'feedId' => 12])];
		$module = $this->moduleFor('alice', $folders, $feeds, $items);
		$listed = $this->decode($module->call('news_list_feeds', [], 'alice'));
		self::assertSame([], $listed['folders']);
		self::assertSame([10], array_column($listed['feeds'], 'id'));
		self::assertSame([], $this->decode($module->call('news_list_items', [], 'alice'))['items']);
		foreach ([11, 12, 99] as $id) {
			try {
				$module->call('news_read_item', ['item_id' => $id], 'alice');
				self::fail('Expected NewsRefusal');
			} catch (NewsRefusal $e) {
				self::assertSame('News article not found.', $e->getMessage());
			}
		}

		try {
			$module->call('news_list_items', ['folder_id' => 2], 'alice');
			self::fail('Expected NewsRefusal');
		} catch (NewsRefusal $e) {
			self::assertSame('News folder not found.', $e->getMessage());
		}

		try {
			$module->call('news_list_items', ['feed_id' => 12], 'alice');
			self::fail('Expected NewsRefusal');
		} catch (NewsRefusal $e) {
			self::assertSame('News feed not found.', $e->getMessage());
		}
	}

	/** @return void Read item converts HTML body to bounded plain text and refuses missing/orphan/failing items safely. */
	public function testReadItemReturnsNeutralizedBoundedBodyAndRefusesSafely(): void {
		$feeds = [new Feed(['id' => 10, 'title' => "Feed\u{202E}", 'url' => 'https://a.example/rss', 'folderId' => 3])];
		$items = [
			new Item([
				'id' => 50,
				'feedId' => 10,
				'title' => "Article\u{202E}",
				'author' => 'Alice',
				'pubDate' => 1767323045,
				'url' => 'https://a.example/50',
				'body' => '<script>x()</script><p>Hello <b>world</b>&#x202E;!</p>',
				'unread' => true,
				'starred' => false,
			]),
			new Item(['id' => 51, 'feedId' => 999, 'title' => 'Orphan', 'body' => '<p>Hidden</p>']),
		];
		$module = $this->moduleFor('alice', [new Folder(['id' => 3, 'name' => 'Active'])], $feeds, $items);

		$payload = $this->decode($module->call('news_read_item', ['item_id' => 50, 'max_chars' => 5], 'alice'));
		self::assertTrue($payload['untrustedNewsData']);
		self::assertSame('Feed�', $payload['item']['feedTitle']);
		self::assertSame(3, $payload['item']['folderId']);
		self::assertSame('Article�', $payload['item']['title']);
		self::assertSame('2026-01-02T03:04:05Z', $payload['item']['pubDate']);
		self::assertSame('Hello', $payload['item']['body']);
		self::assertTrue($payload['item']['truncated']);
		self::assertSame(13, $payload['item']['totalChars']);

		foreach ([51, 999] as $missingId) {
			try {
				$module->call('news_read_item', ['item_id' => $missingId], 'alice');
				self::fail("Expected NewsRefusal for item $missingId");
			} catch (NewsRefusal $e) {
				self::assertSame('News article not found.', $e->getMessage());
			}
		}

		$failingService = $this->createMock(ItemServiceV2::class);
		$failingService->method('find')->willThrowException(new ServiceConflictException('duplicate row details'));
		$conflictModule = $this->buildModule($this->container([
			NewsSurface::FOLDER_SERVICE => new FolderServiceV2([]),
			NewsSurface::FEED_SERVICE => new FeedServiceV2([]),
			NewsSurface::ITEM_SERVICE => $failingService,
		]));
		try {
			$conflictModule->call('news_read_item', ['item_id' => 1], 'alice');
			self::fail('Expected NewsRefusal');
		} catch (NewsRefusal $e) {
			self::assertSame('News article not found.', $e->getMessage());
		}

		$brokenService = $this->createMock(ItemServiceV2::class);
		$brokenService->method('find')->willThrowException(new DoesNotExistException('sql detail'));
		$missingModule = $this->buildModule($this->container([
			NewsSurface::FOLDER_SERVICE => new FolderServiceV2([]),
			NewsSurface::FEED_SERVICE => new FeedServiceV2([]),
			NewsSurface::ITEM_SERVICE => $brokenService,
		]));
		try {
			$missingModule->call('news_read_item', ['item_id' => 1], 'alice');
			self::fail('Expected NewsRefusal');
		} catch (NewsRefusal $e) {
			self::assertSame('News article not found.', $e->getMessage());
		}

		$crashService = $this->createMock(FolderServiceV2::class);
		$crashService->method('findAllForUser')->willThrowException(new RuntimeException('SQLSTATE leak'));
		$crashModule = $this->buildModule($this->container([NewsSurface::FOLDER_SERVICE => $crashService]));
		try {
			$crashModule->call('news_list_feeds', [], 'alice');
			self::fail('Expected NewsRefusal');
		} catch (NewsRefusal $e) {
			self::assertSame('News is currently unavailable.', $e->getMessage());
		}
	}

	/**
	 * @param string $userId Owner UID.
	 * @param list<Folder> $folders Folder entities.
	 * @param list<Feed> $feeds Feed entities.
	 * @param list<Item> $items Item entities.
	 * @return NewsModule Wired News module.
	 */
	private function moduleFor(string $userId, array $folders, array $feeds, array $items): NewsModule {
		return $this->buildModule($this->container([
			NewsSurface::FOLDER_SERVICE => new FolderServiceV2([$userId => $folders]),
			NewsSurface::FEED_SERVICE => new FeedServiceV2([$userId => $feeds]),
			NewsSurface::ITEM_SERVICE => new ItemServiceV2([$userId => $items], array_combine(
				array_map(static fn (Feed $feed) => $feed->getId(), $feeds),
				array_map(static fn (Feed $feed) => $feed->getFolderId(), $feeds),
			)),
		]));
	}

	/** @param array<string, object> $services Native services map. @return ContainerInterface Stubbed container. */
	private function container(array $services): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => $services[$id] ?? throw new RuntimeException("Unexpected service $id"),
		);
		return $container;
	}

	/** @param ContainerInterface $native Native Nextcloud container. @return NewsModule Real NewsModule instance. */
	private function buildModule(ContainerInterface $native): NewsModule {
		$gateway = new NewsGateway($native);
		$tools = [
			ListFeeds::class => new ListFeeds(new ListFeedsHandler($gateway)),
			ListItems::class => new ListItems(new ListItemsHandler($gateway)),
			ReadItem::class => new ReadItem(new ReadItemHandler($gateway)),
		];
		return new NewsModule($this->container($tools));
	}

	/** @param array{content: list<array{type:string, text:string}>} $result Tool output. @return array<string, mixed> */
	private function decode(array $result): array {
		return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}
}
