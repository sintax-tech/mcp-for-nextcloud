<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\News;

use OCA\Mcp\Modules\News\Integration\NewsGateway;
use OCA\Mcp\Modules\News\Integration\NewsSurface;
use OCA\Mcp\Modules\News\NewsRefusal;
use OCA\Mcp\Modules\News\Reading\ListItemsHandler;
use OCA\News\Db\Feed;
use OCA\News\Db\Item;
use OCA\News\Db\ListType;
use OCA\News\Service\FeedServiceV2;
use OCA\News\Service\FolderServiceV2;
use OCA\News\Service\ItemServiceV2;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

require_once __DIR__ . '/NewsNativeStubs.php';

/** Checks cursor continuation under changes and bounded metadata paging across many native batches. */
final class NewsItemPagingTest extends TestCase {
	/** @return void Inserts above and below the boundary and removal of the boundary row do not shift later pages. */
	public function testCursorKeepsItsQueryAndBoundaryWhenArticlesChange(): void {
		$feeds = [new Feed(['id' => 10, 'title' => 'Feed', 'url' => 'https://a.example/rss'])];
		$item = static fn (int $id, int $date): Item => new Item(['id' => $id, 'feedId' => 10, 'pubDate' => $date]);
		$native = new ItemServiceV2(['alice' => [$item(5, 3000), $item(4, 2000), $item(3, 2000), $item(2, 1000), $item(1, 500)]]);
		$handler = $this->handler($feeds, $native);
		$page = $this->decode($handler->handle(['limit' => 2], 'alice'));
		self::assertSame([5, 4], array_column($page['items'], 'id'));

		$native->setItems('alice', [$item(7, 2000), $item(6, 500), $item(3, 2000), $item(2, 1000)]);
		$cursor = $page['nextCursor'];
		$next = $this->decode($handler->handle(['limit' => 2, 'cursor' => $cursor], 'alice'));
		self::assertSame([3, 2], array_column($next['items'], 'id'));
		self::assertSame(2, $next['total']);
		self::assertNull($next['nextCursor']);

		foreach ([['cursor' => 'broken'], ['cursor' => $cursor, 'unread' => true], ['cursor' => $cursor, 'feed_id' => 10]] as $arguments) {
			try {
				$handler->handle($arguments, 'alice');
				self::fail('Expected NewsRefusal');
			} catch (NewsRefusal $e) {
				self::assertStringStartsWith('Invalid News cursor.', $e->getMessage());
			}
		}
	}

	/** @return void A large native catalogue is streamed across batches with a bounded high-water mark. */
	#[RunInSeparateProcess]
	public function testListItemsPeakMemoryIsBoundedAcrossTheArchive(): void {
		$size = 20_000;
		$native = new class ($size) extends ItemServiceV2 {
			public int $calls = 0;

			public function __construct(private readonly int $size) {
			}

			public function newest(string $userId): Entity {
				return new Item(['id' => $this->size]);
			}

			public function findAllWithFilters(string $userId, int $type, int $limit, int $offset, bool $oldestFirst, array $search = [], int $id = 0): array {
				$this->calls++;
				if ($userId !== 'alice' || $type !== ListType::ALL_ITEMS || $limit < 1 || $limit > 32 || $oldestFirst) {
					throw new RuntimeException('Expected a bounded descending-ID page for the authenticated owner');
				}
				$batch = [];
				for ($itemId = $offset === 0 ? $this->size : $offset - 1; $itemId > 0 && count($batch) < $limit; $itemId--) {
					$batch[] = new Item(['id' => $itemId, 'feedId' => 10, 'pubDate' => $itemId === 1 ? 2 : 1,
						'title' => str_repeat((string)$itemId, 256), 'body' => str_repeat('b', 32768), 'searchIndex' => str_repeat('s', 32768)]);
				}
				return $batch;
			}
		};
		$handler = $this->handler([new Feed(['id' => 10, 'url' => 'https://a.example/rss'])], $native);
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$payload = $this->decode($handler->handle(['limit' => 1], 'alice'));
		$peak = memory_get_peak_usage() - $before;
		self::assertGreaterThan(1, $native->calls);
		self::assertLessThan(4 * 1024 * 1024, $peak);
		self::assertSame($size, $payload['total']);
		self::assertSame([1], array_column($payload['items'], 'id'));
		self::assertArrayNotHasKey('body', $payload['items'][0]);
	}

	/** @return iterable<string, array{array<string,bool|int>, string, int}> Filter, native entry point and list type. */
	public static function selectiveQueries(): iterable {
		yield 'feed' => [['feed_id' => 10], 'findAllInFeedWithFilters', ListType::ALL_ITEMS];
		yield 'unread' => [['unread' => true], 'findAllWithFilters', ListType::UNREAD];
		yield 'starred in feed' => [['feed_id' => 10, 'starred' => true], 'findAllWithFilters', ListType::STARRED];
	}

	/** @return void The native scan touches only the 500 candidates in a 50,000-item archive. */
	#[DataProvider('selectiveQueries')]
	public function testNativeFiltersBoundTheNumberOfQueries(array $arguments, string $method, int $type): void {
		$native = $this->createMock(ItemServiceV2::class);
		$native->expects(self::once())->method('newest')->with('alice')->willReturn(new Item(['id' => 50_000]));
		$beforeId = 50_001;
		$native->expects(self::exactly(16))->method($method)->willReturnCallback(static function (
			string $userId, int $selector, int $limit, int $offset, bool $firstFlag, bool|array $lastFlag = [],
			int|array $feedId = 0,
		) use ($method, $type, &$beforeId): array {
			self::assertSame(['alice', 32, $beforeId, false], [$userId, $limit, $offset, $firstFlag]);
			if ($method === 'findAllInFeedWithFilters') {
				self::assertSame([10, false, []], [$selector, $lastFlag, $feedId]);
			} else {
				self::assertSame([$type, [], $type === ListType::STARRED ? 10 : 0], [$selector, $lastFlag, $feedId]);
			}
			$batch = [];
			for ($id = $offset - 1; $id >= 49_501 && count($batch) < $limit; $id--) {
				$beforeId = $id;
				$batch[] = new Item(['id' => $id, 'feedId' => 10, 'pubDate' => $id === 49_501 ? 2000 : 1000,
					'unread' => true, 'starred' => true]);
			}
			return $batch;
		});
		$other = $method === 'findAllWithFilters' ? 'findAllInFeedWithFilters' : 'findAllWithFilters';
		$native->expects(self::never())->method($other);

		$handler = $this->handler([new Feed(['id' => 10, 'url' => 'https://a.example/rss'])], $native);
		$payload = $this->decode($handler->handle($arguments + ['limit' => 1], 'alice'));
		self::assertSame(500, $payload['total']);
		self::assertSame([49_501], array_column($payload['items'], 'id'));
		self::assertIsString($payload['nextCursor']);
	}

	/** @param list<Feed> $feeds Alice's active subscriptions. @return ListItemsHandler Real item reader. */
	private function handler(array $feeds, ItemServiceV2 $native): ListItemsHandler {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[NewsSurface::FOLDER_SERVICE, new FolderServiceV2([])],
			[NewsSurface::FEED_SERVICE, new FeedServiceV2(['alice' => $feeds])],
			[NewsSurface::ITEM_SERVICE, $native],
		]);
		return new ListItemsHandler(new NewsGateway($container));
	}

	/** @param array{content:list<array{text:string}>} $result Tool result. @return array Decoded item page. */
	private function decode(array $result): array {
		return json_decode($result['content'][0]['text'], true, 16, JSON_THROW_ON_ERROR);
	}
}
