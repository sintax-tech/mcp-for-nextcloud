<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\SourceParser;

require __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/tables-write-facts.php';

/** Rebuild the additional Tables 2.5.0 evidence from verified release archives and Nextcloud sources. */
final class Tables250Generator {
	private const ARCHIVE_SHA256 = '5144d6b74f4ea4e907d9942539aade55d9bf3f2e5d0e58468cd2ce5a679a23c4';

	/**
	 * @param string $archives Directory with the official tables-v2.4.0.tar.gz and tables-v2.5.0.tar.gz.
	 * @param string $serverFiles Directory with server-35.0.0-Entity.php and server-35.0.0-QBMapper.php.
	 * @return void Regenerate tables-2.5.0.json.
	 */
	public static function run(string $archives, string $serverFiles): void {
		$previous = self::fixture('tables-2.4.0');
		$manifest = self::fixture('schema-api');
		$tree = sys_get_temp_dir() . '/tables-250-' . bin2hex(random_bytes(8));
		mkdir($tree, 0700);
		try {
			foreach (['2.4.0' => $previous['archiveSha256'], '2.5.0' => self::ARCHIVE_SHA256] as $version => $sha) {
				$archive = $archives . '/tables-v' . $version . '.tar.gz';
				self::verify($archive, $sha);
				(new PharData($archive))->extractTo($tree . '/' . $version . '/apps');
				foreach ($previous['server']['files'] as $path => $sourceSha) {
					$source = $serverFiles . '/server-35.0.0-' . basename($path);
					self::verify($source, $sourceSha);
					$destination = $tree . '/' . $version . '/' . $path;
					if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0700, true);
					copy($source, $destination);
				}
			}

			$root = $tree . '/2.5.0/apps/tables';
			$info = simplexml_load_file($root . '/appinfo/info.xml');
			if ($info === false || (string)$info->version !== '2.5.0') throw new RuntimeException('Unexpected Tables app manifest.');
			$files = array_unique([...array_keys($manifest['sources']['2.4.0']['files']), ...array_keys($previous['identicalRowSources']), 'Constants/UsergroupType.php', 'Service/ContextService.php', 'Db/Context.php', 'Db/ContextNodeRelationMapper.php', 'Db/RowSleeveMapper.php', 'Db/RowSleeve.php', 'Db/Row2.php']);
			sort($files);
			$hashes = ['appinfo/info.xml' => hash_file('sha256', $root . '/appinfo/info.xml')];
			foreach ($files as $file) $hashes['lib/' . $file] = hash_file('sha256', $root . '/lib/' . $file);

			$facts = extract_tables_write_facts($root);
			if ($facts !== $previous['rowWrite']['facts']) throw new RuntimeException('Tables 2.5.0 row behavior differs from the reference pin.');
			$result = [
				'version' => (string)$info->version,
				'url' => 'https://github.com/nextcloud-releases/tables/releases/download/v2.5.0/tables-v2.5.0.tar.gz',
				'sourceCommit' => 'd5eba6db440141ef72b48663db059f919fd751de',
				'archiveSha256' => self::ARCHIVE_SHA256,
				'nextcloud' => ['minimum' => (int)$info->dependencies->nextcloud['min-version'], 'maximum' => (int)$info->dependencies->nextcloud['max-version']],
				'files' => $hashes,
				'surfaceChanges' => self::surfaceChanges($tree, array_keys($previous['surfaces'])),
				'rowWrite' => ['referenceArchiveSha256' => $previous['archiveSha256'], 'facts' => $facts],
			];
			file_put_contents(__DIR__ . '/tables-2.5.0.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		} finally {
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($files as $file) {
				$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
			rmdir($tree);
		}
	}

	/**
	 * @param string $tree Prepared tree for both releases.
	 * @param list<string> $classes Consumed native types from the reference pin.
	 * @return array<string,array<string,mixed>> Surface facets that changed.
	 */
	private static function surfaceChanges(string $tree, array $classes): array {
		$old = new SourceParser($tree . '/2.4.0');
		$new = new SourceParser($tree . '/2.5.0');
		$changes = [];
		foreach ($classes as $class) {
			$before = $old->surface($class) ?? throw new RuntimeException('Missing reference type: ' . $class);
			$after = $new->surface($class) ?? throw new RuntimeException('Missing updated type: ' . $class);
			foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $facet) {
				if (($before[$facet] ?? []) !== ($after[$facet] ?? [])) $changes[$class][$facet] = $after[$facet] ?? [];
			}
		}
		return $changes;
	}

	/**
	 * @param string $file Pinned input file.
	 * @param string $sha Expected SHA-256.
	 * @return void Refuse missing files and mismatches.
	 */
	private static function verify(string $file, string $sha): void {
		if (!is_file($file) || hash_file('sha256', $file) !== $sha) throw new RuntimeException('Source SHA-256 mismatch: ' . $file);
	}

	/**
	 * @param string $name Fixture basename without extension.
	 * @return array<string,mixed> Previously pinned evidence.
	 */
	private static function fixture(string $name): array {
		return json_decode(file_get_contents(__DIR__ . '/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
	}
}

if ($argc !== 3) {
	fwrite(STDERR, "usage: php generate-tables-250.php <archive directory> <pinned server source directory>\n");
	exit(2);
}
Tables250Generator::run($argv[1], $argv[2]);
