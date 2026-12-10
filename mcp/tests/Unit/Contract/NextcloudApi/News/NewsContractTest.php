<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\News;

use OCA\Mcp\Modules\News\Integration\{NewsCapabilities, NewsSurface};
use OCA\Mcp\Platform\Compat\AppEnablement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source contracts from SHA-verified official Nextcloud News archives. Verifies pinned versions, NC compatibility
 * ranges, user scoping / soft-delete exclusions in V2 mappers, and service exception mapping.
 */
final class NewsContractTest extends TestCase {
	/** Directory containing Nextcloud API fixtures. */
	private const FIXTURES = __DIR__ . '/../../../../fixtures/nextcloud-api';

	/**
	 * All compared native News releases recorded in `news-behavior.json`.
	 *
	 * @return iterable<string, array{0:string, 1:array<string, mixed>}>
	 */
	public static function pins(): iterable {
		$records = json_decode(
			(string)file_get_contents(self::FIXTURES . '/news/news-behavior.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		foreach ($records as $version => $record) {
			yield $version => [$version, $record];
		}
	}

	/**
	 * Every aggregate server fixture carries the pinned News sources and compatible NC major range.
	 */
	public function testPinnedSourcesAndOldestSupportedRelease(): void {
		$pins = json_decode(
			(string)file_get_contents(self::FIXTURES . '/news/news-sources.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$behavior = json_decode(
			(string)file_get_contents(self::FIXTURES . '/news/news-behavior.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$this->assertSame(['28.7.0', '29.0.0'], array_keys($behavior));
		$this->assertSame([34 => '28.7.0', 35 => '29.0.0'], NewsCapabilities::PROVEN);
		$this->assertSame('28.7.0', AppEnablement::MINIMUM_VERSIONS['news']);

		foreach ($pins as $major => $pin) {
			$fixture = require self::FIXTURES . '/' . $major . '.php';
			$this->assertSame($pin, $fixture['newsSources']);
			$version = $pin['news']['version'];
			$this->assertSame($behavior[$version]['sha256'], $pin['news']['sha256']);
			$this->assertGreaterThanOrEqual($behavior[$version]['nextcloud']['min'], (int)$major);
			$this->assertLessThanOrEqual($behavior[$version]['nextcloud']['max'], (int)$major);
			foreach ([
				NewsSurface::FOLDER_SERVICE,
				NewsSurface::FEED_SERVICE,
				NewsSurface::ITEM_SERVICE,
				'OCA\\News\\Db\\ListType',
				NewsSurface::FOLDER,
				NewsSurface::FEED,
				NewsSurface::ITEM,
				NewsSurface::NOT_FOUND,
				NewsSurface::CONFLICT,
			] as $class) {
				$this->assertArrayHasKey($class, $fixture['classes']);
				$this->assertNotNull($fixture['classes'][$class], "$class missing on NC $major");
			}
		}
	}

	/**
	 * Native V2 mappers scope every folder, feed, and item query to `$userId` and exclude soft-deleted parents.
	 *
	 * @param string $version Native News release.
	 * @param array<string, mixed> $record Extracted method evidence.
	 */
	#[DataProvider('pins')]
	public function testAllReadsScopeToAuthenticatedUserAndExcludeDeletedFeeds(string $version, array $record): void {
		$methods = $record['methods'];

		$folders = $methods['Db/FolderMapperV2.php::findAllFromUser'];
		$this->assertStringContainsString("where('user_id = :user_id')", $folders);
		$this->assertStringContainsString("andWhere('deleted_at = 0')", $folders);

		$feeds = $methods['Db/FeedMapperV2.php::findAllFromUser'];
		$this->assertStringContainsString("where('feeds.user_id = :user_id')", $feeds);
		$this->assertStringContainsString("andWhere('feeds.deleted_at = 0')", $feeds);
		$this->assertStringContainsString("'unreadCount'", $feeds);

		foreach (['findAllItems', 'findAllFeed', 'findAllFolder'] as $listing) {
			$items = $methods['Db/ItemMapperV2.php::' . $listing];
			$this->assertStringContainsString('innerJoin(', $items);
			$this->assertStringContainsString("andWhere('feeds.user_id = :userId')", $items);
			$this->assertStringContainsString("andWhere('feeds.deleted_at = 0')", $items);
			$this->assertStringContainsString('setMaxResults($limit)', $items);
			$this->assertStringContainsString("'items.id', (\$oldestFirst ? 'ASC' : 'DESC')", $items);
			$this->assertStringContainsString('offsetWhere($oldestFirst)', $items);
		}
		$this->assertStringContainsString('items.id < :offset', $methods['Db/ItemMapperV2.php::offsetWhere']);
		$newest = $methods['Db/ItemMapperV2.php::newest'];
		$this->assertStringContainsString("select('items.id')", $newest);
		$this->assertStringContainsString("where('feeds.user_id = :userId')", $newest);
		$this->assertStringContainsString("addOrderBy('items.id', 'DESC')", $newest);
		$this->assertStringContainsString('setMaxResults(1)', $newest);

		$item = $methods['Db/ItemMapperV2.php::findFromUser'];
		$this->assertStringContainsString('innerJoin(', $item);
		$this->assertStringContainsString("where('feeds.user_id = :user_id')", $item);
		$this->assertStringContainsString("andWhere('items.id = :item_id')", $item);
		$this->assertStringContainsString("andWhere('feeds.deleted_at = 0')", $item);
	}

	/**
	 * Base Service::find maps DB misses/duplicates to ServiceNotFoundException / ServiceConflictException.
	 *
	 * @param string $version Native News release.
	 * @param array<string, mixed> $record Extracted method evidence.
	 */
	#[DataProvider('pins')]
	public function testServiceFindAndListingDelegateCleanly(string $version, array $record): void {
		$methods = $record['methods'];

		$find = $methods['Service/Service.php::find'];
		$this->assertStringContainsString('findFromUser($userId, $id)', $find);
		$this->assertStringContainsString('DoesNotExistException', $find);
		$this->assertStringContainsString('ServiceNotFoundException', $find);
		$this->assertStringContainsString('MultipleObjectsReturnedException', $find);
		$this->assertStringContainsString('ServiceConflictException', $find);

		foreach (['FolderServiceV2', 'FeedServiceV2'] as $service) {
			$list = $methods['Service/' . $service . '.php::findAllForUser'];
			$this->assertStringContainsString('findAllFromUser($userId, $params)', $list);
		}
		$this->assertStringContainsString('findAllItems($id, $userId, $type, $limit, $offset, $oldestFirst, $search)',
			$methods['Service/ItemServiceV2.php::findAllWithFilters']);
		$this->assertStringContainsString('findAllFeed($userId, $feedId, $limit, $offset, $hideRead, $oldestFirst, $search)',
			$methods['Service/ItemServiceV2.php::findAllInFeedWithFilters']);
		$this->assertStringContainsString('findAllFolder($userId, $folderId, $limit, $offset, $hideRead, $oldestFirst, $search)',
			$methods['Service/ItemServiceV2.php::findAllInFolderWithFilters']);
		$this->assertStringContainsString('newest($userId)', $methods['Service/ItemServiceV2.php::newest']);
	}

	/**
	 * Native Entity getter return types match what NewsSurface and NewsGateway rely on across releases.
	 *
	 * @param string $version Native News release.
	 * @param array<string, mixed> $record Extracted method evidence.
	 */
	#[DataProvider('pins')]
	public function testEntityGettersMatchExpectedReturnTypes(string $version, array $record): void {
		$methods = $record['methods'];

		$this->assertStringContainsString(': string', $methods['Db/Folder.php::getName']);
		$this->assertStringContainsString(': ?int', $methods['Db/Folder.php::getParentId']);
		$this->assertStringContainsString(': bool', $methods['Db/Folder.php::getOpened']);

		$this->assertStringContainsString(': ?string', $methods['Db/Feed.php::getTitle']);
		$this->assertStringContainsString(': string', $methods['Db/Feed.php::getUrl']);
		$this->assertStringContainsString(': ?string', $methods['Db/Feed.php::getLink']);
		$this->assertStringContainsString(': ?int', $methods['Db/Feed.php::getFolderId']);
		$this->assertStringContainsString(': int', $methods['Db/Feed.php::getUnreadCount']);
		$this->assertStringContainsString(': int', $methods['Db/Feed.php::getOrdering']);
		$this->assertStringContainsString(': bool', $methods['Db/Feed.php::getPinned']);
		$this->assertStringContainsString(': int', $methods['Db/Feed.php::getUpdateErrorCount']);

		$this->assertStringContainsString(': int', $methods['Db/Item.php::getFeedId']);
		$this->assertStringContainsString(': ?string', $methods['Db/Item.php::getTitle']);
		$this->assertStringContainsString(': ?string', $methods['Db/Item.php::getAuthor']);
		$this->assertStringContainsString(': ?int', $methods['Db/Item.php::getPubDate']);
		$this->assertStringContainsString(': ?string', $methods['Db/Item.php::getUrl']);
		$this->assertStringContainsString(': ?string', $methods['Db/Item.php::getBody']);
		$this->assertStringContainsString(': bool', $methods['Db/Item.php::isUnread']);
		$this->assertStringContainsString(': bool', $methods['Db/Item.php::isStarred']);
	}
}
