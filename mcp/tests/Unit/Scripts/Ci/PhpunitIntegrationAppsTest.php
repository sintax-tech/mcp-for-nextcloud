<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use OCA\Mcp\Scripts\Ci\PhpunitIntegrationApps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegration.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegrationApps.php';

/** The apps a selection of integration tests uses, whose absence ends a cell. */
final class PhpunitIntegrationAppsTest extends TestCase {
	private const TESTS = __DIR__ . '/../../../Integration';

	/** @return iterable<string, array{string, list<string>}> PHPUnit arguments and the parts they need */
	public static function selections(): iterable {
		yield 'the release probe' => ['--filter ReleaseUpgradeTest', []];
		yield 'a folder' => ['--filter Integration.Tables --display-skipped', ['tables']];
		yield 'a class' => ['--filter=NewsModuleTest', ['news']];
		yield 'a data set' => ['--filter testNothingFailedToProvision#1', ['groupfolders', 'files_external', 'talk', 'notes', 'activity']];
		yield 'an expression' => ['--filter ~\\\\(News|Polls)\\\\~', ['polls', 'news']];
		yield 'the last filter' => ['--filter NewsModuleTest --filter Integration.Forms', ['forms']];
		yield 'a filter of tests not known here' => ['--filter testOfNobody', PhpunitIntegrationApps::PARTS];
		yield 'other arguments' => ['--exclude-group deck', PhpunitIntegrationApps::PARTS];
		yield 'everything' => ['', PhpunitIntegrationApps::PARTS];
	}

	/** @param string $arguments PHPUnit arguments @param list<string> $parts expected @return void a filter needs what its tests use, anything unclear needs everything */
	#[DataProvider('selections')]
	public function testASelectionNeedsWhatItsTestsUse(string $arguments, array $parts): void {
		self::assertSame($parts, PhpunitIntegrationApps::required(self::TESTS, 2, '0', $arguments));
	}

	/** @return void between them the shards of a cell need every part, and none needs them all */
	public function testTheShardsOfACellNeedEveryPart(): void {
		foreach (array_unique(array_filter(PhpunitIntegration::cells())) as $count) {
			$all = [];
			for ($shard = 1; $shard <= $count; $shard++) {
				$needed = PhpunitIntegrationApps::required(self::TESTS, $count, (string)$shard, '');
				self::assertNotSame(PhpunitIntegrationApps::PARTS, $needed);
				array_push($all, ...$needed);
			}
			self::assertSame([], array_diff(PhpunitIntegrationApps::PARTS, $all), "$count shards");
		}
	}

	/** @return void a class that asks for an app, and would skip itself or fail without it, is listed with the app */
	public function testEveryAppATestAsksForIsListed(): void {
		$asked = 0;
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TESTS, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if (!str_ends_with($file->getFilename(), 'Test.php')) {
				continue;
			}
			$path = substr($file->getPathname(), strlen(self::TESTS) + 1, -4);
			preg_match_all('/MCP_IT_WITH_([A-Z]+)|(?:isEnabledForAnyone|isEnabledForUser|isInstalled)\(\'(\w+)\'/', (string)file_get_contents($file->getPathname()), $found);
			$apps = array_map(static fn (string $app): string => $app === 'spreed' ? 'talk' : strtolower($app), array_filter([...$found[1], ...$found[2]]));
			$apps = array_intersect(PhpunitIntegrationApps::PARTS, $apps);
			$asked += count($apps);
			self::assertSame([], array_diff($apps, PhpunitIntegrationApps::uses('OCA\\Mcp\\Tests\\Integration\\' . str_replace('/', '\\', $path))), $path . ' belongs in PhpunitIntegrationApps::USES');
		}
		self::assertGreaterThan(50, $asked);
	}
}
