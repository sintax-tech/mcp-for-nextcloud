<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Review;

use InvalidArgumentException;
use LogicException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Tests\Unit\Access\Grants\Migration\GrantFoldRig;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Review notices: appended under the policy mutex, capped, read back, dismissed and reopened by a later append. */
final class ReviewNoticeStoreTest extends TestCase {
	private GrantFoldRig $rig;

	protected function setUp(): void {
		$this->rig = new GrantFoldRig($this);
	}

	public function testAppendCapsAndCountsEveryEntry(): void {
		$store = $this->rig->notices;
		$this->assertNull($store->get('grant_fold'));
		$store->append('grant_fold', []);
		$this->assertNull($store->get('grant_fold'));
		$store->append('grant_fold', [['a' => 1]]);
		$store->append('grant_fold', array_fill(0, ReviewNoticeStore::MAX_ITEMS, ['b' => 2]));
		$notice = $store->get('grant_fold');
		$this->assertSame(ReviewNoticeStore::MAX_ITEMS + 1, $notice['total']);
		$this->assertCount(ReviewNoticeStore::MAX_ITEMS, $notice['items']);
		$this->assertSame(['a' => 1], $notice['items'][0]);
		$this->assertArrayHasKey(ReviewNoticeStore::PREFIX . 'grant_fold', $this->rig->data->app['mcp']);
		$store->dismiss('grant_fold');
		$this->assertNull($store->get('grant_fold'));
		$store->dismiss('grant_fold');
		$store->append('grant_fold', [['c' => 3]]);
		$this->assertSame(['items' => [['c' => 3]], 'total' => 1], $store->get('grant_fold'));
	}

	public function testAnInterleavedWriteWaitsForTheMutexAndNoEntryIsLost(): void {
		$other = $this->rig->notices;
		$refused = null;
		$interleaved = false;
		// The first store reads the notice; another request tries to append between that read and the write.
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(function (string $app, string $key, string $default = '') use ($other, &$refused, &$interleaved): string {
			if (!$interleaved) {
				$interleaved = true;
				try {
					$other->append('grant_fold', [['from' => 'other']]);
				} catch (PolicyUnavailable $e) {
					$refused = $e;
				}
			}
			return (string)($this->rig->data->app[$app][$key] ?? $default);
		});
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->rig->data->app[$app][$key] = $value;
			return true;
		});
		$first = new ReviewNoticeStore($appConfig, $this->rig->writer);
		$first->append('grant_fold', [['from' => 'first']]);
		$this->assertInstanceOf(PolicyUnavailable::class, $refused, 'the other request cannot write while the mutex is held');
		$this->assertSame(['items' => [['from' => 'first']], 'total' => 1], $other->get('grant_fold'));
		// The other request retries after the commit, and both entries are kept.
		$other->append('grant_fold', [['from' => 'other']]);
		$this->assertSame(['items' => [['from' => 'first'], ['from' => 'other']], 'total' => 2], $other->get('grant_fold'));
	}

	public function testAppendHeldNeedsThePolicyTransaction(): void {
		$this->expectException(LogicException::class);
		$this->rig->notices->appendHeld('grant_fold', [['a' => 1]]);
	}

	public function testAnUnreadableNoticeIsNotShown(): void {
		$this->rig->data->app['mcp'][ReviewNoticeStore::PREFIX . 'grant_fold'] = '{"items":{"x":1},"total":1}';
		$this->assertNull($this->rig->notices->get('grant_fold'));
	}

	public function testInvalidIdsAreRefused(): void {
		foreach (['', 'Grant', '1x', 'a-b', str_repeat('a', 41)] as $id) {
			try {
				$this->rig->notices->get($id);
				$this->fail('Id ' . $id . ' must be refused');
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
	public function testAnUnrelatedTransactionCannotAppendAReviewNotice(): void {
		$this->rig->db->beginTransaction();
		try {
			$this->expectException(\LogicException::class);
			$this->expectExceptionMessage('active local policy attempt');
			$this->rig->notices->appendHeld('grant_fold', [['a' => 1]]);
		} finally {
			$this->rig->db->rollBack();
		}
	}

}
