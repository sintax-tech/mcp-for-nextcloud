<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

/** Verifies planned and executed test identities, including every named or numeric dataset, exactly once. */
final class PhpunitCoverage {
	/**
	 * Assigns the unfiltered official inventory to explicit profiles and rejects omissions, overlaps and empty profiles.
	 * @param string $work Disposable report directory containing the PHPUnit inventory XML.
	 * @param array<string,string> $filters Profile selectors.
	 * @return void
	 */
	public static function prepare(string $work, array $filters): void {
		$partitions = self::partition($work . '/inventory.xml', $filters, validate: PhpunitProfiles::assertExplicitInventory(...));
		foreach ($partitions as $name => $ids) {
			echo $name . ': ' . count($ids) . " inventoried cases\n";
		}
		$result = file_put_contents($work . '/inventory.json', json_encode($partitions, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
		if ($result === false) {
			throw new \RuntimeException('Cannot write partition inventory: ' . $work);
		}
	}

	/**
	 * Assigns every selected official identity exactly once, with an optional probe scope.
	 * @param string $inventory PHPUnit inventory XML from the official configuration.
	 * @param array<int|string,string> $filters Selectors by partition.
	 * @param string|null $scope Limit of a pre-existing focused probe. Null inventories the entire suite.
	 * @param callable(list<string>):void|null $validate Additional inventory assertions.
	 * @return array<int|string,list<string>> Sorted identities in each partition.
	 */
	public static function partition(string $inventory, array $filters, ?string $scope = null, ?callable $validate = null): array {
		$xml = self::xml($inventory);
		$partitions = array_fill_keys(array_keys($filters), []);
		$all = [];
		$names = [];
		foreach ($xml->testCaseClass as $class) {
			foreach ($class->testCaseMethod as $method) {
				$base = (string)$class['name'] . '::' . $method['name'];
				if ($scope !== null && preg_match($scope, $base) !== 1) {
					continue;
				}
				$id = (string)$method['id'];
				$names[] = $base;
				$owners = array_keys(array_filter($filters, static fn (string $filter): bool => preg_match($filter, $base) === 1));
				if ($id === '' || count($owners) !== 1 || isset($all[$id])) {
					throw new \RuntimeException('Omitted or duplicated inventory identity: ' . $id);
				}
				$all[$id] = true;
				$partitions[$owners[0]][] = $id;
			}
		}
		if ($validate !== null) {
			$validate($names);
		}
		foreach ($partitions as $name => $ids) {
			if ($ids === []) {
				throw new \RuntimeException('Empty PHPUnit partition: ' . $name);
			}
			sort($ids);
			$partitions[$name] = $ids;
		}
		return $partitions;
	}

	/**
	 * Compares every profile's actual JUnit multiset to its inventory; any omission, duplicate, unexpected case or failure fails.
	 * @param string $work Disposable report directory.
	 * @return void
	 */
	public static function verify(string $work): void {
		$partitions = json_decode((string)file_get_contents($work . '/inventory.json'), true, flags: JSON_THROW_ON_ERROR);
		$official = [];
		foreach (self::xml($work . '/inventory.xml')->xpath('//testCaseMethod') as $method) {
			$official[] = (string)$method['id'];
		}
		$planned = array_merge(...array_values($partitions));
		sort($official);
		sort($planned);
		if ($official !== $planned) {
			throw new \RuntimeException('Planned union differs from the unfiltered official inventory');
		}
		$reports = [];
		foreach (array_keys($partitions) as $profile) {
			$reports[$profile] = $work . '/' . $profile . '.xml';
		}
		self::verifyReports($partitions, $reports);
	}

	/**
	 * Compares all reports against the planned inventory and the exact allowed skips.
	 * @param array<int|string,list<string>> $partitions Expected test identities.
	 * @param array<int|string,string> $reports JUnit paths, indexed by partition.
	 * @param list<string> $expectedSkips Identities that skip in this cell.
	 * @return void
	 */
	public static function verifyReports(array $partitions, array $reports, array $expectedSkips = []): void {
		$total = 0;
		$seen = [];
		$skipped = [];
		$allowed = array_fill_keys($expectedSkips, true);
		foreach ($partitions as $profile => $expected) {
			$actual = [];
			$report = $reports[$profile] ?? throw new \RuntimeException('Missing PHPUnit partition report: ' . $profile);
			foreach (self::xml($report)->xpath('//testcase') as $case) {
				$name = (string)$case['name'];
				if (preg_match('/^(.*) with data set (?:"(.*)"|#(-?[0-9]+))$/s', $name, $match)) {
					$name = $match[1] . '#' . ($match[2] !== '' ? $match[2] : ($match[3] ?? ''));
				}
				$id = (string)$case['class'] . '::' . $name;
				if (isset($seen[$id])) { throw new \RuntimeException('Test executed twice: ' . $id); }
				if (isset($case->failure) || isset($case->error) || isset($case->incomplete)) {
					throw new \RuntimeException('Failing or unexecuted test: ' . $id);
				}
				if (isset($case->skipped)) {
					if (!isset($allowed[$id])) {
						throw new \RuntimeException('Unexpected skipped test: ' . $id);
					}
					$skipped[$id] = true;
				}
				$seen[$id] = true;
				$actual[] = $id;
			}
			sort($expected);
			sort($actual);
			if ($expected !== $actual) {
				throw new \RuntimeException($profile . ': inventory mismatch; missing=' . json_encode(array_values(array_diff($expected, $actual)))
					. '; unexpected=' . json_encode(array_values(array_diff($actual, $expected))));
			}
			$total += count($actual);
			echo '- ' . $profile . ': ' . count($actual) . " cases reported exactly once\n";
		}
		$missingSkips = array_diff_key($allowed, $skipped);
		if ($missingSkips !== []) {
			throw new \RuntimeException('Expected skipped cases changed: ' . implode(', ', array_keys($missingSkips)));
		}
		$message = "Complete official inventory verified: $total cases, no gaps or duplicates";
		echo "\n" . $message . ($skipped === [] ? '' : ' (' . count($skipped) . ' expected skips)') . "\n";
	}

	/**
	 * Loads complete XML; a missing, truncated or empty report is a failing gate.
	 * @param string $path Inventory or JUnit report path.
	 * @return \SimpleXMLElement Parsed document.
	 */
	private static function xml(string $path): \SimpleXMLElement {
		if (!is_file($path) || filesize($path) === 0) { throw new \RuntimeException('Missing or empty report: ' . $path); }
		$xml = simplexml_load_file($path);
		return $xml === false ? throw new \RuntimeException('Invalid XML: ' . $path) : $xml;
	}
}
