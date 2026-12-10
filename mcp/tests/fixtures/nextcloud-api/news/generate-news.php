<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\{FixtureFile, LibScanner, SourceParser};

require __DIR__ . '/../../../../vendor/autoload.php';

/**
 * Regenerates News API surfaces in 34.php / 35.php and captures native method bodies into `news-behavior.json`
 * from SHA-verified official Nextcloud News archives and core server DB base files.
 */
final class NewsFixtureGenerator {
	/**
	 * Extracts one exact PHP method source block without executing it.
	 *
	 * @param string $source PHP file source.
	 * @param string $name Method name.
	 * @return string Full method declaration from `function` through closing brace.
	 */
	public static function method(string $source, string $name): string {
		$tokens = token_get_all($source);
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
				continue;
			}
			$j = $i + 1;
			while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
				$j++;
			}
			if (!isset($tokens[$j]) || !is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
				continue;
			}
			$text = '';
			$depth = 0;
			$opened = false;
			for ($j = $i; $j < $count; $j++) {
				$token = $tokens[$j];
				$text .= is_array($token) ? $token[1] : $token;
				if ($token === '{') {
					$depth++;
					$opened = true;
				}
				if ($token === '}' && --$depth === 0 && $opened) {
					return $text;
				}
			}
		}
		throw new RuntimeException('Missing native method ' . $name);
	}

	/**
	 * Generates News surfaces in aggregate server fixtures and writes `news-behavior.json`.
	 *
	 * @param string $archives Directory holding `news-<version>.tar.gz` and `server-<version>-<file>` caches.
	 */
	public static function run(string $archives): void {
		$pins = json_decode((string)file_get_contents(__DIR__ . '/news-sources.json'), true, 512, JSON_THROW_ON_ERROR);
		$behavior = [];
		foreach ($pins as $major => $pin) {
			$version = $pin['news']['version'];
			$archive = $archives . '/news-' . $version . '.tar.gz';
			if (!is_file($archive)) {
				$archive = $archives . '/v' . $version . '.tar.gz';
			}
			self::verify($archive, $pin['news']['sha256']);
			$tree = sys_get_temp_dir() . '/mcp-nw62-fixture-' . bin2hex(random_bytes(5));
			mkdir($tree, recursive: true);
			try {
				foreach ($pin['server']['files'] as $path => $sha) {
					$file = $archives . '/server-' . $pin['server']['version'] . '-' . basename($path);
					self::verify($file, $sha);
					@mkdir($tree . '/' . dirname($path), recursive: true);
					copy($file, $tree . '/' . $path);
				}
				mkdir($tree . '/unpack');
				(new PharData($archive))->extractTo($tree . '/unpack');
				$roots = glob($tree . '/unpack/*', GLOB_ONLYDIR);
				if ($roots === false || count($roots) !== 1) {
					throw new RuntimeException('Expected one app root');
				}
				mkdir($tree . '/apps');
				rename($roots[0], $tree . '/apps/news');
				$app = $tree . '/apps/news';
				$xml = simplexml_load_file($app . '/appinfo/info.xml');
				if ($xml === false || (string)$xml->version !== $version) {
					throw new RuntimeException('Source version mismatch');
				}
				$fixtureFile = dirname(__DIR__) . '/' . $major . '.php';
				$fixture = require $fixtureFile;
				$parser = new SourceParser($tree);
				$scanner = new LibScanner(dirname(__DIR__, 4) . '/lib');
				foreach (array_keys($scanner->classes()) as $class) {
					if (!str_starts_with($class, 'OCA\\News\\')) {
						continue;
					}
					$surface = $parser->surface($class);
					if ($surface === null) {
						throw new RuntimeException('Missing ' . $class);
					}
					$fixture['classes'][$class] = $surface;
				}
				ksort($fixture['classes']);
				$fixture['newsSources'] = $pin;
				$old = (string)file_get_contents($fixtureFile);
				$header = substr($old, 0, (int)strpos($old, 'return ['));
				FixtureFile::write($fixtureFile, $header, $fixture);
				$methods = [];
				$map = [
					'Service/Service.php' => ['find'],
					'Service/FolderServiceV2.php' => ['findAllForUser'],
					'Service/FeedServiceV2.php' => ['findAllForUser'],
					'Service/ItemServiceV2.php' => ['findAllWithFilters', 'findAllInFeedWithFilters', 'findAllInFolderWithFilters', 'newest'],
					'Db/FolderMapperV2.php' => ['findAllFromUser'],
					'Db/FeedMapperV2.php' => ['findAllFromUser'],
					'Db/ItemMapperV2.php' => ['findAllItems', 'findAllFeed', 'findAllFolder', 'newest', 'offsetWhere', 'findFromUser'],
					'Db/Folder.php' => ['getName', 'getParentId', 'getOpened'],
					'Db/Feed.php' => ['getTitle', 'getUrl', 'getLink', 'getFolderId', 'getUnreadCount', 'getOrdering', 'getPinned', 'getUpdateErrorCount'],
					'Db/Item.php' => ['getFeedId', 'getTitle', 'getAuthor', 'getPubDate', 'getUrl', 'getBody', 'isUnread', 'isStarred'],
				];
				foreach ($map as $file => $names) {
					$source = (string)file_get_contents($app . '/lib/' . $file);
					foreach ($names as $name) {
						$methods[$file . '::' . $name] = self::method($source, $name);
					}
				}
				$behavior[$version] = [
					'sha256' => $pin['news']['sha256'],
					'nextcloud' => [
						'min' => (int)$xml->dependencies->nextcloud['min-version'],
						'max' => (int)$xml->dependencies->nextcloud['max-version'],
					],
					'methods' => $methods,
				];
				echo 'NC' . $major . ' News ' . $version . ' native surfaces and methods generated' . PHP_EOL;
			} finally {
				$files = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS),
					RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ($files as $file) {
					$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
				}
				rmdir($tree);
			}
		}
		file_put_contents(
			__DIR__ . '/news-behavior.json',
			json_encode($behavior, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL
		);
	}

	/**
	 * Rejects unpinned bytes before parsing.
	 *
	 * @param string $path Local source path.
	 * @param string $expected Expected SHA-256 hex digest.
	 */
	private static function verify(string $path, string $expected): void {
		if (!is_file($path) || hash_file('sha256', $path) !== $expected) {
			throw new RuntimeException('Source SHA mismatch: ' . $path);
		}
	}
}

if (count($argv) !== 2) {
	throw new RuntimeException('Usage: generate-news.php <verified archives>');
}
NewsFixtureGenerator::run($argv[1]);
