<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Writes tables-write.json: what each supported Tables release does with a written row that the row write tools rely on,
 * read from the sources of the official tarballs (checked by SHA256, only read as text, never executed):
 * - the parsers RowService::parseValueByColumnType() calls (yes/no, stars, progress, single and multiple selection,
 *   users and groups, number, link, relation): what they make of null and of a valid value;
 * - RowService::create(): validation before RowService::enhanceWithViewDefaults(), which adds the hidden values with the
 *   two-argument ColumnsHelper::resolveSearchValue(), first match per column, without the parser;
 * - the cell mappers every value reaches (number, selection, text): whether the number mapper keeps a missing value empty;
 * - whether RowService applies the column's numberMin/numberMax to every numeric value, stars and progress included;
 * - Row2Mapper::insert()/update() without a transaction, and the events of updateSet() after the write;
 * - the relation parser and validator reading the target before anything else, null included.
 *
 * Usage: php tests/fixtures/nextcloud-api/tables/generate-tables-write.php <archive directory with tables-<version>.tar.gz>
 */

/** The supported releases: the pins of tables-sources.json and the newest of each line. */
const RELEASES = [
	'1.0.0' => 'd03bf0e4147985f556fdb999e2c0fa45ac0bdb98c7bfd6e56bfabb6db8754604',

	'2.0.0' => '75003cd8abde806c5ab56432dd2aba009b3f84c9a40ab3429eb0bd1486665dc9',
	'2.2.2' => 'c2806c1c40b58efdfd1b1f2e2d6f37a19fb0ee34bcf9ee7f26cecb170233ac4f',
	'2.3.2' => '29953270010587fc8c0a95cfaba7b167adafb93d2f1a0a5a89e42f2d2be1cf28',
];

[, $archives] = $argv + [null, null];
if (!is_dir((string)$archives)) {
	fwrite(STDERR, "usage: php generate-tables-write.php <verified archive directory>\n");
	exit(2);
}

require_once __DIR__ . '/tables-write-facts.php';

$versions = [];
foreach (RELEASES as $version => $sha256) {
	$archive = $archives . '/tables-' . $version . '.tar.gz';
	if (!is_file($archive) || hash_file('sha256', $archive) !== $sha256) {
		throw new RuntimeException('Source SHA256 mismatch: ' . $archive);
	}
	$tree = sys_get_temp_dir() . '/mcp-tables-write-' . bin2hex(random_bytes(6));
	mkdir($tree, recursive: true);
	try {
		(new PharData($archive))->extractTo($tree);
		$roots = glob($tree . '/*', GLOB_ONLYDIR) ?: [];
		if (count($roots) !== 1) {
			throw new RuntimeException('Expected one official app root');
		}
		$root = $roots[0];
		$info = simplexml_load_string(write_source($root, 'appinfo/info.xml'));
		if ((string)$info->version !== $version) {
			throw new RuntimeException('Source app version mismatch: ' . $info->version);
		}
		$versions[$version] = extract_tables_write_facts($root);
	} finally {
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $entry) {
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($tree);
	}
}
file_put_contents(__DIR__ . '/tables-write.json', json_encode(['sha256' => RELEASES, 'versions' => $versions], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Generated tables-write.json from ' . implode(', ', array_keys(RELEASES)) . "\n";
