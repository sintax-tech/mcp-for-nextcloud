<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\News;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\App\IAppManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** End-to-end authenticated HTTP proofs for the read-only News module in a pinned Nextcloud News cell. */
#[Group('news')]
final class NewsModuleTest extends IntegrationTestCase {
	private ?ServiceSwitchFixture $serviceSwitch = null;

	/** @var array<string, Credential> */
	private static array $credentials = [];

	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_NEWS') !== '1') {
			$this->markTestSkipped('Pinned News cell only');
		}
		Server::get(IAppManager::class)->loadApp('news');
		$this->serviceSwitch = ServiceSwitchFixture::open();
	}

	protected function tearDown(): void {
		try {
			$this->serviceSwitch?->restore();
		} finally {
			parent::tearDown();
		}
	}

	private function credential(string $uid, string $kind): Credential {
		return self::$credentials[$uid . ':' . $kind] ??= ($kind === 'basic'
			? LoginFactory::basic($uid)
			: LoginFactory::bearer($uid));
	}

	private function client(string $uid, string $kind = 'basic'): McpClient {
		return new McpClient($this->credential($uid, $kind));
	}

	/**
	 * `news.read` starts denied for newly eligible users; granting it exposes exactly the three read-only News tools.
	 */
	public function testDefaultDeniedGrantAndCatalogueVisibility(): void {
		$before = NewsScene::snapshot();
		$deniedTools = $this->toolsList($this->credential(NewsScene::DENIED, 'basic'));
		$this->assertSame([], array_values(array_filter(
			array_column($deniedTools, 'name'),
			static fn (string $name): bool => str_starts_with($name, 'news_')
		)));

		foreach (['news_list_feeds', 'news_list_items', 'news_read_item'] as $tool) {
			$args = $tool === 'news_read_item' ? ['item_id' => NewsScene::ids()['items']['a']] : [];
			$reply = $this->client(NewsScene::DENIED)->tool($tool, $args);
			$this->assertFalse($reply->ok(), $reply->describe());
			$this->assertSame('Unknown tool', $reply->body['error']['message'] ?? null);
		}

		foreach (['basic', 'bearer'] as $kind) {
			$tools = $this->toolsList($this->credential(NewsScene::OWNER, $kind));
			$newsTools = array_values(array_filter(
				$tools,
				static fn (array $tool): bool => str_starts_with((string)$tool['name'], 'news_')
			));
			$this->assertSame(
				['news_list_feeds', 'news_list_items', 'news_read_item'],
				array_column($newsTools, 'name'),
				"owner $kind"
			);
			foreach ($newsTools as $tool) {
				$this->assertTrue($tool['annotations']['readOnlyHint']);
			}
		}

		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(NewsScene::DENIED, 'news', 'read', true);
		try {
			$enabledReply = $this->client(NewsScene::DENIED)->tool('news_list_feeds');
			$this->assertTrue($enabledReply->ok(), $enabledReply->describe());
			$this->assertSame([], $enabledReply->json()['feeds']);
		} finally {
			$policy->setGrant(NewsScene::DENIED, 'news', 'read', false);
		}
		$this->assertSame($before, NewsScene::snapshot());
	}

	/**
	 * `news_list_feeds` neutralizes labels/URLs, counts unreads, omits deleted feeds, and isolates users.
	 */
	public function testListFeedsFoldersAndSoftDeletedExclusion(): void {
		$before = NewsScene::snapshot();
		$ids = NewsScene::ids();

		$reply = $this->client(NewsScene::OWNER, 'bearer')->tool('news_list_feeds');
		$this->assertTrue($reply->ok(), $reply->describe());
		$body = $reply->json();

		$this->assertTrue($body['untrustedNewsData']);
		$this->assertSame(2, $body['totalUnread']);

		$folders = array_column($body['folders'], null, 'id');
		$this->assertEqualsCanonicalizing([$ids['folders']['tech'], $ids['folders']['culture']], array_keys($folders));
		$this->assertSame("Tech\u{FFFD}Feeds", $folders[$ids['folders']['tech']]['name']);
		$this->assertSame(1, $folders[$ids['folders']['tech']]['unreadCount']);
		$this->assertFalse($folders[$ids['folders']['culture']]['opened']);
		$this->assertSame(0, $folders[$ids['folders']['culture']]['unreadCount']);

		$feeds = array_column($body['feeds'], null, 'id');
		$this->assertSame([$ids['feeds']['linux'], $ids['feeds']['science']], array_keys($feeds));
		$this->assertArrayNotHasKey($ids['feeds']['deleted'], $feeds);
		$this->assertArrayNotHasKey($ids['feeds']['other'], $feeds);
		$this->assertSame("Linux \u{FFFD}Weekly", $feeds[$ids['feeds']['linux']]['title']);
		$this->assertTrue($feeds[$ids['feeds']['linux']]['pinned']);
		$this->assertSame(1, $feeds[$ids['feeds']['linux']]['unreadCount']);
		$this->assertNull($feeds[$ids['feeds']['science']]['link']);
		$this->assertSame(2, $feeds[$ids['feeds']['science']]['updateErrorCount']);

		$otherFeeds = $this->client(NewsScene::OTHER)->tool('news_list_feeds')->json()['feeds'];
		$this->assertSame([$ids['feeds']['other']], array_column($otherFeeds, 'id'));
		$this->assertSame($before, NewsScene::snapshot());
	}

	/**
	 * `news_list_items` orders explicitly, supports folder/feed/unread/starred filters and cursor paging, and omits bodies.
	 */
	public function testListItemsFiltersOrderPaginationAndNoBody(): void {
		$before = NewsScene::snapshot();
		$ids = NewsScene::ids();
		$client = $this->client(NewsScene::OWNER);

		$all = $client->tool('news_list_items');
		$this->assertTrue($all->ok(), $all->describe());
		$body = $all->json();
		$this->assertSame('pubDate desc, id desc', $body['order']);
		$this->assertSame([$ids['items']['c'], $ids['items']['b'], $ids['items']['a']], array_column($body['items'], 'id'));
		foreach ($body['items'] as $item) {
			$this->assertArrayNotHasKey('body', $item);
		}

		$page1 = $client->tool('news_list_items', ['limit' => 2])->json();
		$this->assertSame([$ids['items']['c'], $ids['items']['b']], array_column($page1['items'], 'id'));
		$this->assertIsString($page1['nextCursor']);
		$page2 = $client->tool('news_list_items', ['limit' => 2, 'cursor' => $page1['nextCursor']])->json();
		$this->assertSame([$ids['items']['a']], array_column($page2['items'], 'id'));
		$this->assertNull($page2['nextCursor']);

		$unreadInTech = $client->tool('news_list_items', [
			'folder_id' => $ids['folders']['tech'],
			'unread' => true,
		])->json();
		$this->assertSame([$ids['items']['a']], array_column($unreadInTech['items'], 'id'));

		$feed = $client->tool('news_list_items', ['feed_id' => $ids['feeds']['linux']])->json();
		$this->assertSame([$ids['items']['b'], $ids['items']['a']], array_column($feed['items'], 'id'));
		$this->assertSame(2, $feed['total']);
		$unread = $client->tool('news_list_items', ['unread' => true])->json();
		$this->assertSame([$ids['items']['c'], $ids['items']['a']], array_column($unread['items'], 'id'));
		$this->assertSame(2, $unread['total']);
		$starredInFeed = $client->tool('news_list_items', ['feed_id' => $ids['feeds']['linux'], 'starred' => true])->json();
		$this->assertSame([$ids['items']['b']], array_column($starredInFeed['items'], 'id'));

		$starred = $client->tool('news_list_items', ['starred' => true])->json();
		$this->assertSame([$ids['items']['c'], $ids['items']['b']], array_column($starred['items'], 'id'));

		$this->assertTrue($client->tool('news_list_items', ['feed_id' => $ids['feeds']['deleted']])->isError());
		$this->assertTrue($client->tool('news_list_items', ['feed_id' => $ids['feeds']['other']])->isError());
		$this->assertTrue($client->tool('news_list_items', ['folder_id' => $ids['folders']['other']])->isError());
		$missingFeed = $client->tool('news_list_items', ['feed_id' => 2147483647]);
		$missingFolder = $client->tool('news_list_items', ['folder_id' => 2147483647]);
		foreach (['removed_folder', 'removed_ancestor'] as $key) {
			$feed = $client->tool('news_list_items', ['feed_id' => $ids['feeds'][$key]]);
			$folder = $client->tool('news_list_items', ['folder_id' => $ids['folders'][$key]]);
			$this->assertTrue($feed->isError(), $feed->describe());
			$this->assertTrue($folder->isError(), $folder->describe());
			$this->assertSame($missingFeed->text(), $feed->text());
			$this->assertSame($missingFolder->text(), $folder->text());
		}
		$this->assertSame($before, NewsScene::snapshot());
	}

	/**
	 * `news_read_item` converts HTML to neutralized plain text, bounds max_chars, and hides foreign/deleted items.
	 */
	public function testReadItemNeutralizesHtmlBidiTruncatesAndIsolatesUsers(): void {
		$before = NewsScene::snapshot();
		$ids = NewsScene::ids();
		$client = $this->client(NewsScene::OWNER, 'bearer');

		$itemA = $client->tool('news_read_item', ['item_id' => $ids['items']['a']]);
		$this->assertTrue($itemA->ok(), $itemA->describe());
		$aData = $itemA->json()['item'];
		$this->assertSame("Kernel\u{FFFD}Notes", $aData['title']);
		$this->assertSame("Alice\u{FFFD}Dev", $aData['author']);
		$this->assertSame("Hello world\nLine two\u{FFFD}safe", $aData['body']);
		$this->assertFalse($aData['truncated']);

		$itemB = $client->tool('news_read_item', ['item_id' => $ids['items']['b'], 'max_chars' => 200]);
		$this->assertTrue($itemB->ok(), $itemB->describe());
		$bData = $itemB->json()['item'];
		$this->assertTrue($bData['truncated']);
		$this->assertSame(500, $bData['totalChars']);
		$this->assertSame(200, mb_strlen($bData['body'], 'UTF-8'));

		$deleted = $client->tool('news_read_item', ['item_id' => $ids['items']['deleted']]);
		$foreign = $client->tool('news_read_item', ['item_id' => $ids['items']['other']]);
		$absent = $client->tool('news_read_item', ['item_id' => 2147483647]);
		foreach ([$deleted, $foreign, $absent] as $failure) {
			$this->assertTrue($failure->isError(), $failure->describe());
		}
		$this->assertSame($foreign->text(), $absent->text());
		$this->assertSame($deleted->text(), $absent->text());
		foreach (['removed_folder', 'removed_ancestor'] as $key) {
			$failure = $client->tool('news_read_item', ['item_id' => $ids['items'][$key]]);
			$this->assertTrue($failure->isError(), $failure->describe());
			$this->assertSame($absent->text(), $failure->text());
		}
		$this->assertSame($before, NewsScene::snapshot());
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function toolsList(Credential $credential): array {
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: ' . $credential->authorization(),
			'Content-Type: application/json',
			'Accept: application/json, text/event-stream',
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status']);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['result']['tools'];
	}
}
