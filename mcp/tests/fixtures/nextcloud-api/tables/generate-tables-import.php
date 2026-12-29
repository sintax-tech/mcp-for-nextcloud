<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Modules\Tables\Integration\ImportApiShape;
use OCA\Mcp\Modules\Tables\Integration\ImportSources;
use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\SourceParser;

require __DIR__ . '/../../../../vendor/autoload.php';

/** Rebuild tables-import.json from the official Tables 2.4.0 and 2.5.0 archives, extracted as <directory>/<version>/tables. */
final class TablesImportGenerator {
	/**
	 * @param string $releases directory with one extracted archive for each version
	 * @return void
	 */
	public static function run(string $releases): void {
		$pins = [];
		foreach (ImportSources::releases() as $version) {
			$root = $releases . '/' . $version . '/tables';
			$known = json_decode((string)file_get_contents(__DIR__ . '/tables-' . $version . '.json'), true, 512, JSON_THROW_ON_ERROR);
			$info = simplexml_load_file($root . '/appinfo/info.xml');
			if ($info === false || (string)$info->version !== $version) throw new RuntimeException('Not Tables ' . $version . ': ' . $root);
			if ($version === '2.5.0' && hash_file('sha256', $root . '/appinfo/info.xml') !== $known['files']['appinfo/info.xml']) throw new RuntimeException('Not the pinned archive: ' . $root);

			$files = [];
			foreach (array_keys(ImportSources::of($version)) as $name) {
				$path = 'lib/' . str_replace('\\', '/', substr($name, strlen('OCA\\Tables\\'))) . '.php';
				$files[$path] = hash_file('sha256', $root . '/' . $path);
				if ($version === '2.5.0' && isset($known['files'][$path]) && $known['files'][$path] !== $files[$path]) throw new RuntimeException('Not the pinned file: ' . $path);
			}
			$pins[$version] = ['archiveSha256' => $known['archiveSha256'], 'files' => $files, 'surfaces' => self::surfaces($root, array_keys(ImportSources::of($version)))];
		}
		file_put_contents(__DIR__ . '/tables-import.json', json_encode($pins, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
	}

	/**
	 * @param string $root extracted app
	 * @param list<string> $pinned classes whose files are pinned
	 * @return array<string, array{fields:list<string>, methods:array<string, list<string>>, types:array<string, list<string>>}> only the members the import uses, the types they name and the pinned classes
	 */
	private static function surfaces(string $root, array $pinned): array {
		$tree = sys_get_temp_dir() . '/tables-import-' . bin2hex(random_bytes(8));
		mkdir($tree . '/apps', 0700, true);
		symlink($root, $tree . '/apps/tables');
		try {
			$parser = new SourceParser($tree);
			$found = [];
			foreach (ImportApiShape::MEMBERS as [$class, $member]) {
				$surface = $parser->surface($class) ?? throw new RuntimeException('Missing type: ' . $class);
				$found[$class] ??= ['fields' => [], 'methods' => [], 'types' => []];
				if (str_starts_with($member, '@')) {
					if (!in_array(substr($member, 1), $surface['publicFields'] ?? $surface['fields'], true)) throw new RuntimeException('Missing field: ' . $class . $member);
					$found[$class]['fields'][] = substr($member, 1);
					continue;
				}
				$found[$class]['methods'][$member] = $surface['methods'][$member] ?? throw new RuntimeException('Missing method: ' . $class . '::' . $member);
				$found[$class]['types'][$member] = $surface['types'][$member];
			}
			foreach (ImportApiShape::MEMBERS as [, , $parameters, $result]) {
				foreach ([$result, ...array_column($parameters, 'type')] as $type) {
					$type = ltrim($type, '?');
					if (!str_starts_with($type, 'OCA\\Tables\\') || isset($found[$type])) continue;
					if ($parser->surface($type) === null) throw new RuntimeException('Missing type: ' . $type);
					$found[$type] = ['fields' => [], 'methods' => [], 'types' => []];
				}
			}
			foreach ($pinned as $class) {
				if ($parser->surface($class) === null) throw new RuntimeException('Missing type: ' . $class);
				$found[$class] ??= ['fields' => [], 'methods' => [], 'types' => []];
			}
			ksort($found);
			return $found;
		} finally {
			unlink($tree . '/apps/tables');
			rmdir($tree . '/apps');
			rmdir($tree);
		}
	}
}

if ($argc !== 2) {
	fwrite(STDERR, "usage: php generate-tables-import.php <directory with 2.4.0/tables and 2.5.0/tables>\n");
	exit(2);
}
TablesImportGenerator::run($argv[1]);
