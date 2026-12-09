<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Review;

use InvalidArgumentException;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\TestCase;

/** Review notices: appended, capped, read back, dismissed and reopened by a later append. */
final class ReviewNoticeStoreTest extends TestCase {
	public function testAppendCapsAndCountsEveryEntry(): void {
		$data = new InMemoryConfig();
		$store = new ReviewNoticeStore($data->appConfig($this));
		$this->assertNull($store->get('grant_fold'));
		$store->append('grant_fold', []);
		$this->assertNull($store->get('grant_fold'));
		$store->append('grant_fold', [['a' => 1]]);
		$store->append('grant_fold', array_fill(0, ReviewNoticeStore::MAX_ITEMS, ['b' => 2]));
		$notice = $store->get('grant_fold');
		$this->assertSame(ReviewNoticeStore::MAX_ITEMS + 1, $notice['total']);
		$this->assertCount(ReviewNoticeStore::MAX_ITEMS, $notice['items']);
		$this->assertSame(['a' => 1], $notice['items'][0]);
		$this->assertArrayHasKey(ReviewNoticeStore::PREFIX . 'grant_fold', $data->app['mcp']);
		$store->dismiss('grant_fold');
		$this->assertNull($store->get('grant_fold'));
		$store->dismiss('grant_fold');
		$store->append('grant_fold', [['c' => 3]]);
		$this->assertSame(['items' => [['c' => 3]], 'total' => 1], $store->get('grant_fold'));
	}

	public function testAnUnreadableNoticeIsNotShown(): void {
		$data = new InMemoryConfig();
		$data->app['mcp'][ReviewNoticeStore::PREFIX . 'grant_fold'] = '{"items":{"x":1},"total":1}';
		$this->assertNull((new ReviewNoticeStore($data->appConfig($this)))->get('grant_fold'));
	}

	public function testInvalidIdsAreRefused(): void {
		$store = new ReviewNoticeStore((new InMemoryConfig())->appConfig($this));
		foreach (['', 'Grant', '1x', 'a-b', str_repeat('a', 41)] as $id) {
			try {
				$store->get($id);
				$this->fail('Id ' . $id . ' must be refused');
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
