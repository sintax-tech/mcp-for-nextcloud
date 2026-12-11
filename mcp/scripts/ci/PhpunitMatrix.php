<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

/** Reconciles the inventories and reports downloaded from every required job of a workflow. */
final class PhpunitMatrix {
	/** @var list<string> PHP versions that must each report a full unit inventory. */
	public const PHP_VERSIONS = ['8.2', '8.3', '8.4', '8.5'];

	/**
	 * Each PHP version must report its own complete, independent unit inventory.
	 * @param string $root Downloaded test artifacts directory.
	 * @return void
	 */
	public static function verifyUnit(string $root): void {
		$root = rtrim($root, '/');
		$artifacts = [];
		foreach (self::PHP_VERSIONS as $version) {
			$jobs = [];
			foreach (PhpunitProfiles::groups() as $group => $profiles) {
				$jobs[$root . "/phpunit-reports-$version-$group"] = array_combine($profiles, $profiles);
			}
			echo "\n### PHPUnit (PHP $version)\n\n";
			self::verifyCell($jobs, PhpunitProfiles::filters(sharded: true), validate: PhpunitProfiles::assertExplicitInventory(...));
			array_push($artifacts, ...array_keys($jobs));
		}
		self::verifyArtifacts($root, $artifacts);
	}

	/**
	 * Each Nextcloud/database/install mode must report its whole integration inventory.
	 * The release probes report just their original filtered cases.
	 * @param string $root Downloaded integration artifacts directory.
	 * @return void
	 */
	public static function verifyIntegration(string $root): void {
		$root = rtrim($root, '/');
		$artifacts = [];
		foreach (PhpunitIntegration::cells() as $cell => $count) {
			$jobs = [];
			$filters = PhpunitIntegration::filters($count);
			foreach (array_keys($filters) as $shard) {
				$suffix = $count === 0 ? '' : "-shard-$shard";
				$jobs[$root . "/integration-reports-$cell$suffix"] = [$shard => 'junit'];
			}
			echo "\n### $cell\n\n";
			self::verifyCell($jobs, $filters, PhpunitIntegration::expectedSkips($cell),
				$count === 0 ? PhpunitIntegration::probeScope() : null);
			array_push($artifacts, ...array_keys($jobs));
		}
		self::verifyArtifacts($root, $artifacts);
	}

	/**
	 * Every shard inventories the official configuration before filtering. Check
	 * the workers agree about that inventory, then reconcile each JUnit report.
	 * @param array<string,array<int|string,string>> $jobs Artifact directories and report names by partition.
	 * @param array<int|string,string> $filters Expected partition selectors.
	 * @param list<string> $expectedSkips Identities that should report an existing skip.
	 * @param string|null $scope Limit for a pre-existing focused probe.
	 * @param callable(list<string>):void|null $validate Additional inventory assertions.
	 * @return void
	 */
	private static function verifyCell(array $jobs, array $filters, array $expectedSkips = [], ?string $scope = null, ?callable $validate = null): void {
		$inventory = null;
		$reports = [];
		foreach ($jobs as $directory => $files) {
			$partition = PhpunitCoverage::partition($directory . '/inventory.xml', $filters, $scope, $validate);
			$inventory ??= $partition;
			if ($inventory !== $partition) {
				throw new \RuntimeException('Worker inventory differs: ' . $directory);
			}
			foreach ($files as $name => $file) {
				if (isset($reports[$name])) {
					throw new \RuntimeException('Duplicate PHPUnit partition report: ' . $name);
				}
				$reports[$name] = $directory . "/$file.xml";
			}
			$expectedFiles = ['inventory.xml', ...array_map(static fn (string $file): string => "$file.xml", array_values($files))];
			$unexpected = array_diff(array_map('basename', glob($directory . '/*.xml') ?: []), $expectedFiles);
			if ($unexpected !== []) {
				throw new \RuntimeException('Unexpected PHPUnit report in ' . $directory . ': ' . implode(', ', $unexpected));
			}
		}
		PhpunitCoverage::verifyReports($inventory ?? throw new \RuntimeException('No worker inventories'), $reports, $expectedSkips);
	}

	/**
	 * Checks that the downloaded directories match the expected matrix.
	 * @param string $root Artifact download directory.
	 * @param list<string> $expected Exact directories expected for this matrix.
	 * @return void
	 */
	private static function verifyArtifacts(string $root, array $expected): void {
		$actual = glob($root . '/*', GLOB_ONLYDIR) ?: [];
		sort($actual);
		sort($expected);
		if ($actual !== $expected) {
			throw new \RuntimeException('Test artifact mismatch; missing=' . implode(', ', array_diff($expected, $actual))
				. '; unexpected=' . implode(', ', array_diff($actual, $expected)));
		}
	}
}
