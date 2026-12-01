<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\CollectionExclusionStore;
use OCA\Mcp\Access\Excluding\CollectionIdentity;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Administrative exclusions use only their own versioned config and always reread policy. */
final class CollectionExclusionStoreTest extends TestCase {
	/** @return void Missing config is a legitimate empty selection without granting access elsewhere. */
	public function testMissingSettingHasNoExclusions(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->with('mcp', 'excluded_collections', '{"v":1,"rules":[]}', true)
			->willReturn('{"v":1,"rules":[]}');
		self::assertFalse((new CollectionExclusionStore($config))->excludes(new CollectionIdentity('deck.board', '7')));
	}

	/** @return void A new exclusion is seen by the same service at the next effect boundary. */
	public function testRereadAndTypedCollision(): void {
		$raw = '{"v":1,"rules":[]}';
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::exactly(4))->method('clearCache')->with(false);
		$config->method('getValueString')->willReturnCallback(static function () use (&$raw): string { return $raw; });
		$store = new CollectionExclusionStore($config);
		$regular = new CollectionIdentity('calendar.collection', '7');
		self::assertFalse($store->excludes($regular));
		$raw = '{"v":1,"rules":[{"ruleId":"rule-a","kind":"calendar.collection","resourceId":"7","createdAt":1796120000}]}';
		self::assertTrue($store->excludes($regular));
		self::assertFalse($store->excludes(new CollectionIdentity('calendar.subscription', '7')));
		self::assertFalse($store->excludes(new CollectionIdentity('deck.board', '7')));
	}

	/** @return void Corruption cannot silently disable a protection or expose raw stored data. */
	public function testMalformedSettingsFailClosed(): void {
		$rule = ['ruleId' => 'rule-a', 'kind' => 'deck.board', 'resourceId' => '7', 'createdAt' => 1796120000];
		$invalid = ['', '{', 'null', '[]', '{"v":2,"rules":[]}', '{"v":1,"rules":{}}'];
		foreach ([['kind' => 'unknown'], ['resourceId' => 7], ['resourceId' => '07'], ['createdAt' => 'yesterday'], ['title' => 'Private content']] as $change) {
			$invalid[] = json_encode(['v' => 1, 'rules' => [array_merge($rule, $change)]]);
		}
		$invalid[] = json_encode(['v' => 1, 'rules' => [$rule, $rule]]);
		foreach ($invalid as $raw) {
			$config = $this->createMock(IAppConfig::class);
			$config->method('getValueString')->willReturn($raw);
			try {
				(new CollectionExclusionStore($config))->excludes(new CollectionIdentity('deck.board', '8'));
				self::fail('Invalid configuration was treated as empty');
			} catch (PolicyUnavailable $failure) {
				self::assertStringNotContainsString('Private content', $failure->getMessage());
			}
		}
	}

	/** @return void Failure to invalidate or read the native cache refuses admission. */
	public function testNativeFailuresFailClosed(): void {
		foreach (['clearCache', 'getValueString'] as $method) {
			$config = $this->createMock(IAppConfig::class);
			$config->method($method)->willThrowException(new RuntimeException('private config'));
			try {
				(new CollectionExclusionStore($config))->excludes(new CollectionIdentity('deck.board', '7'));
				self::fail('Unavailable configuration was treated as empty');
			} catch (PolicyUnavailable $failure) {
				self::assertStringNotContainsString('private config', $failure->getMessage());
			}
		}
	}
	/** @return void Shortcut detection validates the same current document and keeps collection kinds distinct. */
	public function testShortcutPresenceIsTypedAndFresh(): void {
		$raw = '{"v":1,"rules":[]}';
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(static function () use (&$raw): string { return $raw; });
		$store = new CollectionExclusionStore($config);
		self::assertFalse(CollectionExclusionStore::hasKind($store->snapshot(), 'deck.board'));
		$raw = '{"v":1,"rules":[{"ruleId":"rule-a","kind":"deck.board","resourceId":"7","createdAt":1796120000}]}';
		self::assertTrue(CollectionExclusionStore::hasKind($store->snapshot(), 'deck.board'));
		self::assertFalse(CollectionExclusionStore::hasKind($store->snapshot(), 'calendar.collection'));
		self::assertFalse(CollectionExclusionStore::hasKind($store->snapshot(), 'calendar.subscription'));
		$raw = '{}';
		$this->expectException(PolicyUnavailable::class);
		CollectionExclusionStore::hasKind($store->snapshot(), 'deck.board');
	}

}
