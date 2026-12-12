<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\News\Integration\NewsGateway;
use OCA\Mcp\Modules\News\Integration\NewsSurface;
use OCA\Mcp\Modules\News\NewsModule;
use OCA\Mcp\Modules\News\Reading\ListFeedsHandler;
use OCA\Mcp\Modules\News\Reading\ListItemsHandler;
use OCA\Mcp\Modules\News\Reading\ReadItemHandler;
use OCA\Mcp\Modules\News\Tools\ListFeeds;
use OCA\Mcp\Modules\News\Tools\ListItems;
use OCA\Mcp\Modules\News\Tools\ReadItem;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Modules\News\NewsDiscoveryProbe;
use OCA\News\Db\Feed;
use OCA\News\Db\Folder;
use OCA\News\Db\Item;
use OCA\News\Service\FeedServiceV2;
use OCA\News\Service\FolderServiceV2;
use OCA\News\Service\ItemServiceV2;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../../Modules/News/NewsNativeStubs.php';

/** Exercises all three read-only News tools end to end through McpProtocol, ToolRegistry, and NewsGateway. */
final class NewsEffectsContractTest extends TestCase {
	private const ACTOR = EffectsGate::USER;

	private EffectsGate $gate;
	private bool $capabilityEnabled = true;
	private bool $crashFolders = false;
	private int $nativeLookups = 0;

	/** @return void Assemble the MCP endpoint with a fail-closed News discovery probe and native V2 ledger. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$this->gate->serve(
			fn (): array => [$this->module()],
			fn (): CapabilityRegistry => new CapabilityRegistry([new NewsDiscoveryProbe($this->capabilityEnabled)], new NullLogger()),
		);
	}

	/** @return void Revoking news.read or losing capability or guest restriction fails closed before touching News. */
	public function testDeniedGrantMissingCapabilityAndGuestFailClosedWithoutTouchingNativeServices(): void {
		$this->gate->grant('news', 'read', false);
		foreach (['news_list_feeds' => [], 'news_list_items' => [], 'news_read_item' => ['item_id' => 101]] as $tool => $args) {
			$denied = $this->gate->call($tool, $args)['body'];
			self::assertSame('Unknown tool', $denied->error->message ?? null, $tool);
		}
		self::assertSame(0, $this->nativeLookups);

		$this->gate->grant('news', 'read', true);
		$this->gate->guest(['files', 'spreed']);
		$guest = $this->gate->call('news_list_feeds', [])['body'];
		self::assertSame('Unknown tool', $guest->error->message ?? null);
		self::assertSame(0, $this->nativeLookups);

		$this->gate->guest(null);
		$this->capabilityEnabled = false;
		$unavailable = $this->gate->call('news_list_items', [])['body'];
		self::assertSame('Unknown tool', $unavailable->error->message ?? null);
		self::assertSame(0, $this->nativeLookups);
	}

	/** @return void Explicit newest-first ordering, neutralized untrusted text, safe URLs, and generic refusals. */
	public function testReadToolsReturnNeutralizedOrderedPayloadsAndGenericRefusals(): void {
		$feeds = $this->payload('news_list_feeds', []);
		self::assertTrue($feeds['untrustedNewsData']);
		self::assertSame(3, $feeds['totalUnread']);
		self::assertSame([1, 2], array_column($feeds['folders'], 'id'));
		self::assertSame('Zulu�', $feeds['folders'][1]['name']);
		self::assertSame([10, 11], array_column($feeds['feeds'], 'id'));
		self::assertNull($feeds['feeds'][1]['link']);

		$items = $this->payload('news_list_items', ['limit' => 2]);
		self::assertSame('pubDate desc, id desc', $items['order']);
		self::assertSame([103, 102], array_column($items['items'], 'id'));
		self::assertArrayNotHasKey('body', $items['items'][0]);
		self::assertNull($items['items'][1]['url']);
		self::assertIsString($items['nextCursor']);
		$next = $this->payload('news_list_items', ['limit' => 2, 'cursor' => $items['nextCursor']]);
		self::assertSame([101], array_column($next['items'], 'id'));
		self::assertNull($next['nextCursor']);

		$article = $this->payload('news_read_item', ['item_id' => 103, 'max_chars' => 5]);
		self::assertTrue($article['untrustedNewsData']);
		self::assertSame('Article�', $article['item']['title']);
		self::assertSame('Hello', $article['item']['body']);
		self::assertTrue($article['item']['truncated']);
		self::assertSame(13, $article['item']['totalChars']);

		$missing = $this->gate->call('news_read_item', ['item_id' => 104])['body'];
		self::assertTrue($missing->result->isError ?? false);
		self::assertSame('News article not found.', $missing->result->content[0]->text);

		$this->crashFolders = true;
		$crashed = $this->gate->call('news_list_feeds', [])['body'];
		self::assertTrue($crashed->result->isError ?? false);
		self::assertSame('News is currently unavailable.', $crashed->result->content[0]->text);
	}

	/**
	 * @param string $tool Tool name.
	 * @param array<string, mixed> $arguments Tool call arguments.
	 * @return array<string, mixed> Decoded JSON tool response.
	 */
	private function payload(string $tool, array $arguments): array {
		$reply = $this->gate->call($tool, $arguments)['body'];
		self::assertFalse($reply->result->isError ?? false, $tool);
		return json_decode($reply->result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
	}

	/** @return NewsModule Wired News module for one MCP request. */
	private function module(): NewsModule {
		$folders = [
			new Folder(['id' => 2, 'name' => "Zulu\u{202E}", 'parentId' => null, 'opened' => true]),
			new Folder(['id' => 1, 'name' => 'Alpha', 'parentId' => null, 'opened' => false]),
		];
		$feeds = [
			new Feed(['id' => 11, 'title' => 'Beta', 'url' => 'https://b.example/rss', 'link' => 'javascript:evil()', 'folderId' => 2, 'unreadCount' => 1, 'ordering' => 1, 'pinned' => false]),
			new Feed(['id' => 10, 'title' => 'Pinned', 'url' => 'https://p.example/rss', 'link' => 'https://p.example', 'folderId' => 1, 'unreadCount' => 2, 'ordering' => 5, 'pinned' => true]),
		];
		$items = [
			new Item(['id' => 101, 'feedId' => 10, 'title' => 'Older', 'pubDate' => 1000, 'url' => 'https://p.example/101', 'body' => '<p>Old</p>', 'unread' => true, 'starred' => false]),
			new Item(['id' => 102, 'feedId' => 11, 'title' => 'Unsafe Link', 'pubDate' => 2000, 'url' => 'javascript:alert(1)', 'body' => '<p>Two</p>', 'unread' => false, 'starred' => true]),
			new Item(['id' => 103, 'feedId' => 10, 'title' => "Article\u{202E}", 'pubDate' => 2000, 'url' => 'https://p.example/103', 'body' => '<script>x()</script><p>Hello <b>world</b>&#x202E;!</p>', 'unread' => true, 'starred' => false]),
			new Item(['id' => 104, 'feedId' => 999, 'title' => 'Orphan', 'pubDate' => 3000, 'body' => '<p>Secret</p>', 'unread' => true, 'starred' => false]),
		];

		$folderService = $this->crashFolders
			? $this->crashingFolderService()
			: new FolderServiceV2([self::ACTOR => $folders]);

		$native = $this->createMock(ContainerInterface::class);
		$native->method('get')->willReturnCallback(function (string $id) use ($folderService, $feeds, $items): object {
			$this->nativeLookups++;
			return match ($id) {
				NewsSurface::FOLDER_SERVICE => $folderService,
				NewsSurface::FEED_SERVICE => new FeedServiceV2([self::ACTOR => $feeds]),
				NewsSurface::ITEM_SERVICE => new ItemServiceV2([self::ACTOR => $items]),
				default => throw new RuntimeException($id),
			};
		});

		$gateway = new NewsGateway($native);
		$tools = $this->createMock(ContainerInterface::class);
		$toolMap = [
			ListFeeds::class => new ListFeeds(new ListFeedsHandler($gateway)),
			ListItems::class => new ListItems(new ListItemsHandler($gateway)),
			ReadItem::class => new ReadItem(new ReadItemHandler($gateway)),
		];
		$tools->method('get')->willReturnCallback(static fn (string $id): object => $toolMap[$id] ?? throw new RuntimeException($id));
		return new NewsModule($tools);
	}

	/** @return FolderServiceV2 Folder service stub that throws an internal database error. */
	private function crashingFolderService(): FolderServiceV2 {
		$service = $this->createMock(FolderServiceV2::class);
		$service->method('findAllForUser')->willThrowException(new RuntimeException('SQLSTATE leak'));
		return $service;
	}
}
