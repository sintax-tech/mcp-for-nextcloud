<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\{CalendarCollections, DeckCollections, CollectionExclusionCatalog, CollectionExclusionConfig, NativeCollectionResources};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Read-only coherent windows, stable metadata paging and complete rules without a writer mutex. */
final class CollectionExclusionCatalogTest extends TestCase {
	/** @return void A rule remains removable when names are unavailable, without inventing an empty policy. */
	public function testRuleListSurvivesUnavailableNamesWithoutInventingDefaults(): void {
		$page = $this->catalog(self::raw([self::rule('rule-a', 'calendar.collection', '7', 1796120000)]), failure: true)->index('root');
		self::assertSame('7', $page['revision']); self::assertSame(1, $page['totalRules']);
		self::assertTrue($page['metadataUnavailable']);
		self::assertSame(['id' => 'rule-a', 'kind' => 'calendar.collection', 'resourceId' => '7', 'createdAt' => 1796120000,
			'name' => null, 'found' => false], $page['entries'][0]);
	}

	/** @return void Native collection metadata and the already-excluded flag use the same stable revision. */
	public function testNativeSelectorReturnsPolicyRevisionAndMatchingRule(): void {
		$page = $this->catalog(self::raw([self::rule('rule-a', 'calendar.collection', '7')]), [self::metadata('7', 'Shared collection')])
			->candidates('root', 'calendar.collection', 1, 'Shared');
		self::assertSame('7', $page['revision']);
		self::assertSame([['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Shared collection', 'excluded' => true]], $page['items']);
		self::assertFalse($page['hasMore']);
	}

	/** @return void Absent config is an empty rule list and never triggers native enrichment. */
	public function testEmptyListDoesNotReadNativeCollections(): void {
		$page = $this->catalog(null, nativeReads: 0)->index('root');
		self::assertSame(['revision' => '7', 'entries' => [], 'totalRules' => 0, 'page' => 1, 'pageSize' => 50,
			'hasMore' => false, 'metadataUnavailable' => false], $page);
	}

	/** @return void Reading remains possible at the final valid revision without requiring a counter increment. */
	public function testReadAcceptsTheMaximumPersistedRevision(): void {
		$maximum = \OCA\Mcp\Platform\Numbers\DecimalCounter::MAX;
		self::assertSame($maximum, $this->catalog(null, revisions: [$maximum, $maximum], nativeReads: 0)->index('root')['revision']);
	}

	/** @return void A corrupt rule document refuses the complete read before querying names. */
	public function testCorruptDocumentFailsClosed(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->catalog('{}', revisions: ['7'], nativeReads: 0)->index('root');
	}

	/** @return void One changed revision retries without a write lock and never enriches stale rows. */
	public function testChangedRevisionRetriesTheCompleteReadWindow(): void {
		$old = self::raw([self::rule('old', 'calendar.collection', '7')]);
		$new = self::raw([self::rule('new', 'calendar.subscription', '8')]);
		$page = $this->catalog([$old, $new], [self::metadata('8', 'Feed', 'calendar.subscription')], ['7', '8', '8', '8'], configReads: 2)->index('root');
		self::assertSame('8', $page['revision']); self::assertSame('new', $page['entries'][0]['id']);
		self::assertSame('Feed', $page['entries'][0]['name']);
	}

	/** @return void Repeated revision movement cannot return a mixed or partial policy. */
	public function testRepeatedRevisionChangesFailClosed(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->catalog(self::raw([]), revisions: ['7', '8', '8', '9'], nativeReads: 0, configReads: 2)->index('root');
	}

	/** @return void A mixed regular/subscription page enumerates the common Calendar source only once. */
	public function testMixedCalendarKindsShareOneNativeRead(): void {
		$page = $this->catalog(self::raw([
			self::rule('regular', 'calendar.collection', '7', 1), self::rule('feed', 'calendar.subscription', '7', 2),
		]), [self::metadata('7', 'Regular'), self::metadata('7', 'Feed', 'calendar.subscription')])->index('root');
		self::assertSame(['feed', 'regular'], array_column($page['entries'], 'id'));
		self::assertSame(['Feed', 'Regular'], array_column($page['entries'], 'name'));
	}

	/** @return void Rule order uses createdAt descending and opaque id ascending before each page cut. */
	public function testRulePaginationHasStableTieOrderAndCorrectHasMore(): void {
		$rules = array_map(static fn (int $id): array => self::rule(sprintf('rule-%03d', $id), 'calendar.collection', (string)$id), range(51, 1));
		foreach ([1, 2] as $number) {
			$page = $this->catalog(self::raw($rules))->index('root', $number);
			self::assertSame(51, $page['totalRules']); self::assertSame($number === 1, $page['hasMore']);
			self::assertSame($number, $page['page']);
			self::assertSame($number === 1 ? array_map(static fn (int $id): string => sprintf('rule-%03d', $id), range(1, 50)) : ['rule-051'], array_column($page['entries'], 'id'));
		}
	}

	/** @return void Candidate order is independent of native iteration, including duplicate names across pages. */
	public function testCandidatePaginationSortsBeforeCutting(): void {
		$rows = array_map(static fn (int $id): array => self::metadata((string)$id, 'Same name'), range(52, 1));
		foreach ([1, 2] as $number) {
			$page = $this->catalog(null, $rows)->candidates('root', 'calendar.collection', $number);
			self::assertSame($number === 1, $page['hasMore']);
			self::assertSame(array_map('strval', $number === 1 ? range(1, 50) : [51, 52]), array_column($page['items'], 'resourceId'));
		}
		$page = $this->catalog(null, [self::metadata('1', 'beta'), self::metadata('2', 'alpha'), self::metadata('3', 'Alpha')])->candidates('root', 'calendar.collection');
		self::assertSame(['Alpha', 'alpha', 'beta'], array_column($page['items'], 'name'));
	}

	/** @return void Candidate failure never becomes a partial or empty successful selector. */
	public function testNativeCandidateFailureIsUnavailable(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->expectExceptionMessage('Collection metadata unavailable');
		$this->catalog(null, failure: true)->candidates('root', 'calendar.collection');
	}

	/** @return void Invalid actor, family, bounds and search bytes are refused before storage or native reads. */
	public function testInputValidationPrecedesEveryRead(): void {
		foreach ([['root', 'calendar.collection', 0, ''], ['root', 'calendar.collection', 10001, ''], ['root', 'unknown', 1, ''],
			['root', 'calendar.collection', 1, str_repeat('a', 101)], ['root', 'calendar.collection', 1, "a\0b"],
			['root', 'calendar.collection', 1, "\xff"], ["bad\0actor", 'calendar.collection', 1, '']] as [$actor, $kind, $page, $search]) {
			$state = $this->createMock(PolicyStateMapper::class); $state->expects(self::never())->method('state');
			$config = $this->createMock(IAppConfig::class); $config->expects(self::never())->method('clearCache');
			$calendars = $this->createMock(CalendarCollections::class); $calendars->expects(self::never())->method('collections');
			$catalog = new CollectionExclusionCatalog($state, new CollectionExclusionConfig($config), new NativeCollectionResources($calendars, $this->createMock(DeckCollections::class)));
			try { $catalog->candidates($actor, $kind, $page, $search); self::fail('Invalid query reached policy'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}

	/** @param string|list<string>|null $raw Local config or consecutive snapshots.
	 * @param list<array> $metadata Native Calendar metadata. @param list<string> $revisions Window counter observations.
	 * @param bool $failure Native discovery failure. @param int $nativeReads Expected native reads.
	 * @param int $configReads Expected fresh config reads. @return CollectionExclusionCatalog Read-only collaborators with explicit write refusals.
	 */
	private function catalog(string|array|null $raw, array $metadata = [], array $revisions = ['7', '7'], bool $failure = false, int $nativeReads = 1, int $configReads = 1): CollectionExclusionCatalog {
		$stateReads = 0;
		$state = $this->createMock(PolicyStateMapper::class);
		$state->expects(self::never())->method('acquire'); $state->expects(self::never())->method('compareAndSet');
		$state->expects(self::exactly(count($revisions)))->method('state')->willReturnCallback(static function () use (&$stateReads, $revisions): array {
			return ['revision' => $revisions[$stateReads++]];
		});
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn($raw !== null);
		$config->expects(self::exactly($configReads))->method('clearCache')->with(false);
		if ($raw === null) { $config->expects(self::never())->method('getValueString'); }
		else { $config->expects(self::exactly($configReads))->method('getValueString')->willReturnOnConsecutiveCalls(...(is_array($raw) ? $raw : array_fill(0, $configReads, $raw))); }
		$native = $this->createMock(CalendarCollections::class);
		$native->expects(self::exactly($nativeReads))->method('collections')->with('root')->willReturnCallback(static function () use (&$stateReads, $revisions, $metadata, $failure): array {
			self::assertSame(count($revisions), $stateReads, 'Native metadata must be outside the completed coherent read window');
			if ($failure) { throw new RuntimeException('Native service offline'); }
			return $metadata;
		});
		$boards = $this->createMock(DeckCollections::class); $boards->expects(self::never())->method('collections');
		return new CollectionExclusionCatalog($state, new CollectionExclusionConfig($config), new NativeCollectionResources($native, $boards));
	}

	/** @param string $id Opaque id. @param string $kind Family. @param string $resource Native id.
	 * @param int $createdAt Creation of the rule. @return array Valid stored rule fixture.
	 */
	private static function rule(string $id, string $kind, string $resource, int $createdAt = 1): array {
		return ['ruleId' => $id, 'kind' => $kind, 'resourceId' => $resource, 'createdAt' => $createdAt];
	}

	/** @param list<array> $rules Stored rules. @return string Complete versioned policy. */
	private static function raw(array $rules): string { return json_encode(['v' => 1, 'rules' => $rules], JSON_THROW_ON_ERROR); }

	/** @param string $id Native resource. @param string $name Native name. @param string $kind Family.
	 * @return array Native metadata, never event contents.
	 */
	private static function metadata(string $id, string $name, string $kind = 'calendar.collection'): array {
		return ['kind' => $kind, 'resourceId' => $id, 'name' => $name];
	}
}
