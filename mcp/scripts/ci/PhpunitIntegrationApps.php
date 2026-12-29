<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

/** What the harness must have installed for the integration tests a run selects; a test of a missing app skips itself. */
final class PhpunitIntegrationApps {
	private const PREFIX = 'OCA\\Mcp\\Tests\\Integration\\';
	/** Every part of harness.sh provision. */
	public const PARTS = ['groupfolders', 'files_external', 'talk', 'notes', 'calendar', 'contacts', 'guests', 'activity', 'deck', 'mail', 'tables', 'forms', 'polls', 'collectives', 'news'];
	/** Parts by the start of the class name below the integration namespace; every start that matches counts. */
	private const USES = [
		'Activity\\' => ['activity', 'calendar', 'deck', 'forms', 'notes', 'tables'],
		'Calendar\\' => ['calendar'],
		'Calendar\\McpExternalGuestsTest' => ['mail'],
		'Collectives\\' => ['collectives'],
		'Contacts\\' => ['contacts'],
		'Deck\\' => ['deck', 'activity'],
		'Exclusion\\' => ['groupfolders', 'files_external', 'talk', 'notes', 'activity'],
		'Exclusion\\TalkReferenceTest' => ['calendar', 'deck'],
		'Files\\CopyMoveFilePolicyTest' => ['groupfolders'],
		'Files\\CrossStorageMoveHttpTest' => ['groupfolders'],
		'Files\\DownloadPermissionHttpTest' => ['notes'],
		'Files\\HashFileTest' => ['groupfolders', 'activity'],
		'Forms\\' => ['forms'],
		'Guests\\' => ['guests', 'calendar', 'contacts', 'deck', 'notes', 'talk'],
		'Mail\\' => ['mail'],
		'News\\' => ['news'],
		'Notes\\' => ['notes'],
		'Policy\\CalendarScopeTest' => ['calendar'],
		'Policy\\ModuleDenialHttpTest' => ['notes'],
		'Policy\\ScopeRealProofTest' => ['talk'],
		'Polls\\' => ['polls'],
		'Routines\\' => ['calendar', 'deck', 'mail', 'talk'],
		'Tables\\' => ['tables'],
		'Talk\\' => ['talk'],
	];

	/**
	 * The selection of harness.sh test: the filter of the PHPUnit arguments, else the shard, else the whole suite.
	 * @param string $tests Folder of the integration tests.
	 * @param int $count Number of shards in the cell.
	 * @param string $shard Shard number, or 0 for none.
	 * @param string $arguments PHPUnit arguments, separated by spaces.
	 * @return list<string> Parts the selected tests use; all of them when the selection is not understood.
	 */
	public static function required(string $tests, int $count, string $shard, string $arguments): array {
		$filter = self::filter($arguments);
		if ($filter === null) {
			if ($shard === '0' || trim($arguments) !== '') {
				return self::PARTS;
			}
			$filter = PhpunitIntegration::filters($count)[$shard] ?? throw new \RuntimeException('Unknown integration shard');
		}
		$selected = array_filter(self::tests($tests), static fn (string $test): bool => preg_match($filter, $test) === 1);
		if ($selected === []) {
			return self::PARTS;
		}
		return array_values(array_intersect(self::PARTS, array_merge(...array_map(self::uses(...), array_values($selected)))));
	}

	/** @param string $test Class or test, with its namespace. @return list<string> Parts it uses. */
	public static function uses(string $test): array {
		$parts = [];
		foreach (self::USES as $start => $used) {
			if (str_starts_with($test, self::PREFIX . $start)) {
				array_push($parts, ...$used);
			}
		}
		return $parts;
	}

	/** @param string $arguments PHPUnit arguments. @return string|null The last --filter as PHPUnit reads it, without its data set, which is not known here. */
	private static function filter(string $arguments): ?string {
		if (preg_match_all('/(?:^|\s)--filter[=\s]\s*(\S+)/', $arguments, $matches) < 1) {
			return null;
		}
		$filter = $matches[1][array_key_last($matches[1])];
		return @preg_match($filter, '') !== false ? $filter : '/' . str_replace('/', '\\/', (string)preg_replace('/[#@].*/', '', $filter)) . '/i';
	}

	/** @param string $folder Folder of the integration tests. @return list<string> Every class with tests, and each test it declares, shared ones under the class or trait that declares them. */
	private static function tests(string $folder): array {
		$tests = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
			$path = substr($file->getPathname(), strlen($folder) + 1);
			if ($file->getExtension() !== 'php' || str_starts_with($path, 'ci/')) {
				continue;
			}
			preg_match_all('/\bfunction (test\w+)/', (string)file_get_contents($file->getPathname()), $methods);
			if ($methods[1] !== [] || str_ends_with($path, 'Test.php')) {
				$class = self::PREFIX . str_replace('/', '\\', substr($path, 0, -4)) . '::';
				array_push($tests, $class, ...array_map(static fn (string $method): string => $class . $method, $methods[1]));
			}
		}
		return $tests;
	}
}
