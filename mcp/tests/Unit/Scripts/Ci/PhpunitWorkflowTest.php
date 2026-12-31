<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use OCA\Mcp\Scripts\Ci\PhpunitMatrix;
use OCA\Mcp\Scripts\Ci\PhpunitProfiles;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegration.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitMatrix.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitProfiles.php';

/** Keeps the verification entry points aligned with the jobs and directory groups they verify. */
final class PhpunitWorkflowTest extends TestCase {
	/** @return void Each scheduled PHP version and group is represented in the unit verifier. */
	public function testUnitWorkflowMatchesTheVerifier(): void {
		$workflow = (string)file_get_contents(dirname(__DIR__, 5) . '/.github/workflows/tests.yml');
		self::assertSame(PhpunitMatrix::PHP_VERSIONS, $this->axis($workflow, 'php-version'));
		self::assertSame(array_keys(PhpunitProfiles::groups()), $this->axis($workflow, 'group'));
	}

	/** @return void Check the shard sizes and the scheduled entries, including both release probes. */
	public function testIntegrationWorkflowMatchesTheVerifier(): void {
		$workflow = (string)file_get_contents(dirname(__DIR__, 5) . '/.github/workflows/integration.yml');
		$modes = $this->axis($workflow, 'mode');
		$baseShards = array_map('intval', $this->axis($workflow, 'shard'));
		self::assertSame(1, preg_match('/^        cell:\n(.*?)^        include:\n(.*?)^    env:\n/ms', $workflow, $matrix));

		$aliases = [];
		$configured = [];
		$scheduled = [];
		$mailProfiles = [];
		foreach (preg_split('/^          - /m', $matrix[1], flags: PREG_SPLIT_NO_EMPTY) as $entry) {
			$cell = $this->cellName($entry);
			if (preg_match('/^&(\w+)/', $entry, $alias) === 1) {
				$aliases[$alias[1]] = $cell;
			}
			foreach ($modes as $mode) {
				$shards = '/\bshards: \{[^}\n]*\b' . preg_quote($mode, '/') . ': (\d+)/';
				$configured["$cell-$mode"] = preg_match($shards, $entry, $count) === 1 ? (int)$count[1] : 2;
				$scheduled["$cell-$mode"] = $baseShards;
			}
		}
		foreach (preg_split('/^          - /m', $matrix[2], flags: PREG_SPLIT_NO_EMPTY) as $entry) {
			self::assertSame(1, preg_match('/^mode: (\w+)\n/', $entry, $mode));
			self::assertSame(1, preg_match('/^            shard: (\d+)$/m', $entry, $shard));
			if (preg_match('/^            cell: \*(\w+)$/m', $entry, $alias) === 1) {
				self::assertArrayHasKey($alias[1], $aliases);
				$cell = $aliases[$alias[1]] . '-' . $mode[1];
				self::assertArrayHasKey($cell, $scheduled);
				$scheduled[$cell][] = (int)$shard[1];
				continue;
			}
			if (preg_match("/^              mail_profile: '([^']+)'$/m", $entry, $profile) === 1) {
				self::assertSame('0', $shard[1]);
				$mailProfiles[] = $profile[1];
				continue;
			}
			self::assertSame(1, preg_match('/^            baseline: (\S+)$/m', $entry, $baseline));
			$cell = $this->cellName($entry) . '-' . $mode[1] . '-' . $baseline[1];
			self::assertArrayNotHasKey($cell, $scheduled);
			$configured[$cell] = 0;
			$scheduled[$cell] = [(int)$shard[1]];
		}

		sort($mailProfiles);
		self::assertSame(['6.0.1', 'upgrade'], $mailProfiles);

		$expected = PhpunitIntegration::cells();
		ksort($expected);
		ksort($configured);
		self::assertSame($expected, $configured);
		foreach ($expected as $cell => $count) {
			sort($scheduled[$cell]);
			self::assertSame($count === 0 ? [0] : range(1, $count), $scheduled[$cell], $cell);
		}
		self::assertSame([1, 2, 3], $scheduled['nc34-mariadb-fresh']);
		self::assertSame([1, 2, 3], $scheduled['nc35-mariadb-upgrade']);
	}

	/** @return void Every directory has one owner and the order-sensitive directories share a shard. */
	public function testIntegrationKeepsOrderSensitiveDirectoriesTogether(): void {
		$root = dirname(__DIR__, 3) . '/Integration';
		$auth = ['Compat', 'OAuth', 'Policy', 'Last'];
		$directories = glob($root . '/*', GLOB_ONLYDIR);
		self::assertIsArray($directories);
		$directories = [...array_map('basename', $directories), 'NewDirectory'];
		foreach ([2, 3, 4] as $count) {
			$filters = PhpunitIntegration::filters($count);
			$owners = [];
			foreach ($directories as $directory) {
				$id = 'OCA\\Mcp\\Tests\\Integration\\' . $directory . '\\MatrixExampleTest::testExample';
				$matches = array_filter($filters, static fn (string $filter): bool => preg_match($filter, $id) === 1);
				self::assertCount(1, $matches, "$count shards, $directory");
				$owners[$directory] = array_key_first($matches);
			}
			self::assertSame($count, $owners['NewDirectory']);
			$authOwners = array_intersect_key($owners, array_flip($auth));
			self::assertCount(count($auth), $authOwners);
			self::assertCount(1, array_unique($authOwners), "$count shards");
		}
	}

	/**
	 * Reads a scalar matrix axis from the workflow's flow-style list.
	 * @param string $workflow Workflow source.
	 * @param string $axis Matrix axis name.
	 * @return list<string> Axis values without quotes.
	 */
	private function axis(string $workflow, string $axis): array {
		$pattern = '/^        ' . preg_quote($axis, '/') . ': \[([^\n]+)\]$/m';
		self::assertSame(1, preg_match($pattern, $workflow, $match));
		return array_map(static fn (string $value): string => trim($value, " \t'\""), explode(',', $match[1]));
	}

	/**
	 * Reads the cell prefix used by downloaded artifacts.
	 * @param string $entry The workflow's pinned Nextcloud and database cell.
	 * @return string Cell prefix.
	 */
	private function cellName(string $entry): string {
		self::assertSame(1, preg_match("/\\bnc: '(\\d+)'\\s+db: (\\w+)/", $entry, $cell));
		return 'nc' . $cell[1] . '-' . $cell[2];
	}
}
