<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\{CalendarCollections, DeckCollections, CollectionExclusionCatalog, CollectionExclusionConfig, NativeCollectionResources};
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Admin reads a coherent revision/rule snapshot and native collection metadata outside the policy mutex. */
final class CollectionExclusionCatalogTest extends TestCase {
	/** @return void A rule remains removable when native metadata is unavailable; an error never becomes an empty rule list. */
	public function testRuleListSurvivesUnavailableNamesWithoutInventingDefaults(): void {
		$catalog = $this->catalog(true);
		$page = $catalog->index('root', 1);
		self::assertSame('7', $page['revision']); self::assertSame(1, $page['totalRules']);
		self::assertTrue($page['metadataUnavailable']);
		self::assertSame(['id' => 'rule-a', 'kind' => 'calendar.collection', 'resourceId' => '7', 'createdAt' => 1796120000,
			'name' => null, 'found' => false], $page['entries'][0]);
	}

	/** @return void Collection names are native metadata; the selector shows its already-excluded state without reading objects. */
	public function testNativeSelectorReturnsPolicyRevisionAndMatchingRule(): void {
		$page = $this->catalog(false)->candidates('root', 'calendar.collection', 1, 'Shared');
		self::assertSame('7', $page['revision']);
		self::assertSame([['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Shared collection', 'excluded' => true]], $page['items']);
		self::assertFalse($page['hasMore']);
	}

	/** @param bool $fail Native service fails. @return CollectionExclusionCatalog Focused snapshot and metadata collaborators. */
	private function catalog(bool $fail): CollectionExclusionCatalog {
		$locked = false;
		$execution = $this->createMock(PolicyExecutionContract::class);
		$execution->method('underMutex')->willReturnCallback(static function ($read) use (&$locked) { $locked = true; try { return $read(); } finally { $locked = false; } });
		$state = $this->createMock(PolicyStateMapper::class); $state->method('state')->willReturn(['revision' => '7']);
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturnCallback(function () use (&$locked): string {
			self::assertTrue($locked);
			return '{"v":1,"rules":[{"ruleId":"rule-a","kind":"calendar.collection","resourceId":"7","createdAt":1796120000}]}';
		});
		$native = $this->createMock(CalendarCollections::class);
		$native->method('collections')->willReturnCallback(function () use (&$locked, $fail): array {
			self::assertFalse($locked);
			if ($fail) { throw new RuntimeException('Native service offline'); }
			return [['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Shared collection']];
		});
		return new CollectionExclusionCatalog($execution, $state, new CollectionExclusionConfig($config),
			new NativeCollectionResources($native, $this->createMock(DeckCollections::class)));
	}
}
