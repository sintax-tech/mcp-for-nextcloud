<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Modules\Collectives\Integration\CollectivesSurface;
use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\{FixtureFile,LibScanner,SourceParser};

require __DIR__ . '/../../../../vendor/autoload.php';
require __DIR__ . '/CollectivesCallGraph.php';
require __DIR__ . '/CollectivesSourcePins.php';
require __DIR__ . '/CollectivesDiagnostics.php';
require __DIR__ . '/CollectivesCoreProof.php';
require __DIR__ . '/CollectivesSqlProof.php';

/**
 * Regenerates the Collectives surfaces of tests/fixtures/nextcloud-api/<major>.php, collectives-behavior.json and
 * collectives-read-chains.json from the SHA-verified archives of collectives-sources.json. Nothing is executed:
 * classes are parsed, the native methods whose behaviour the module relies on are copied verbatim as evidence, and
 * the chains are followed with the pinned OCP and Circles types of each major. Every proof of
 * collectives-external-leaves.json is checked against the pinned file it quotes.
 *
 * Usage: php generate-collectives.php <directory with v<version>.tar.gz, ocp-<server>.tar.gz, server-<server>-<file>
 *   circles-<server>-<file>, vendor-<package>-<reference>.tar.gz, and sql-<major>-<path hash>.php>
 * SQL files are cached by cache-collectives-sql.php from the whole-SHA-pinned official server tarballs.
 */
final class CollectivesFixtureGenerator {
	/** Native methods recorded per release, by file under lib/. */
	/**
	 * The native entry points each kind of MCP call reaches. `read`: every read, plan and read-back (collectives, folder,
	 * pages by find, page file, the edit check and the entities projected); `search`: the content search.
	 */
	public const CHAINS = [
		'read' => ['OCA\\Collectives\\Service\\CollectiveService::getCollectives', 'OCA\\Collectives\\Service\\CollectiveService::getCollective',
			'OCA\\Collectives\\Service\\PageService::getFolder', 'OCA\\Collectives\\Service\\PageService::find',
			'OCA\\Collectives\\Service\\PageService::getPageFile', 'OCA\\Collectives\\Service\\PageService::verifyEditPermissions',
			'OCA\\Collectives\\Db\\Collective::canEdit', 'OCA\\Collectives\\Db\\Collective::getName', 'OCA\\Collectives\\Db\\Collective::jsonSerialize',
			'OCA\\Collectives\\Model\\PageInfo::jsonSerialize'],
		'search' => ['OCA\\Collectives\\Service\\SearchService::searchCollective'],
	];

	public const METHODS = [
		'Service/PageService.php' => ['verifyEditPermissions', 'getPageFile', 'getFolder', 'getPagesFromFolder', 'findAll', 'createBase', 'create', 'move',
			'find', 'getPageByFile', 'getParentPageId', 'getIndexPageFile'],
		'Service/CollectiveServiceBase.php' => ['getCollective'],
		'Service/CollectiveService.php' => ['getCollectives'],
		'Service/SearchService.php' => ['searchCollective'],
		'Fs/UserFolderHelper.php' => ['getUserFolderSetting', 'get'],
		'Listeners/NodeWrittenListener.php' => ['handle'],
		'Model/PageInfo.php' => ['jsonSerialize'],
		'Db/Collective.php' => ['canEdit', 'jsonSerialize'],
	];

	/**
	 * @param string $archives directory of the pinned archives
	 * @param bool $additional whether to record newer releases alongside the baseline fixtures
	 * @return void writes the surfaces, behaviour and read chains
	 */
	public static function run(string $archives, bool $additional): void {
		// Every pinned tree is parsed in full.
		ini_set('memory_limit', '2G');
		$pins = $additional ? CollectivesSourcePins::additional()
			: json_decode(file_get_contents(__DIR__ . '/collectives-sources.json'), true, 512, JSON_THROW_ON_ERROR);
		$sqlPins = json_decode(file_get_contents(__DIR__ . '/collectives-sql-sources.json'), true, 512, JSON_THROW_ON_ERROR);
		$diagnostics = json_decode((string)file_get_contents(__DIR__ . '/collectives-external-leaves.json'), true, 512, JSON_THROW_ON_ERROR)['function trigger_error']['callers'];
		$behavior = [];
		$chains = [];
		foreach ($pins as $case => $pin) {
			$major = $pin['major'] ?? $case;
			$version = $pin['collectives']['version'];
			$tree = sys_get_temp_dir() . '/mcp-collectives-fixture-' . bin2hex(random_bytes(5));
			mkdir($tree . '/unpack', recursive: true);
			try {
				self::verify($archives . '/v' . $version . '.tar.gz', $pin['collectives']['sha256']);
				foreach ($pin['server']['files'] as $path => $sha) {
					$file = $archives . '/server-' . $pin['server']['version'] . '-' . basename($path);
					self::verify($file, $sha);
					@mkdir($tree . '/' . dirname($path), recursive: true);
					copy($file, $tree . '/' . $path);
				}
				// The types the chains are read with: the pinned OCP and the Circles classes Collectives calls.
				$ocp = $archives . '/ocp-' . $pin['ocp']['version'] . '.tar.gz';
				self::verify($ocp, $pin['ocp']['sha256']);
				mkdir($tree . '/ocp');
				(new PharData($ocp))->extractTo($tree . '/ocp');
				mkdir($tree . '/types/OCA', recursive: true);
				rename(glob($tree . '/ocp/*', GLOB_ONLYDIR)[0] . '/OCP', $tree . '/types/OCP');
				foreach ($pin['circles']['files'] as $path => $sha) {
					$file = $archives . '/circles-' . $pin['circles']['version'] . '-' . basename($path);
					self::verify($file, $sha);
					foreach (['/circles/' . $path, '/types/OCA/Circles/' . substr($path, strlen('lib/'))] as $target) {
						@mkdir(dirname($tree . $target), recursive: true);
						copy($file, $tree . $target);
					}
				}
				(new PharData($archives . '/v' . $version . '.tar.gz'))->extractTo($tree . '/unpack');
				$roots = glob($tree . '/unpack/*', GLOB_ONLYDIR);
				if (count($roots) !== 1) {
					throw new RuntimeException('Expected one app root');
				}
				mkdir($tree . '/apps');
				rename($roots[0], $tree . '/apps/collectives');
				$app = $tree . '/apps/collectives';
				$xml = simplexml_load_file($app . '/appinfo/info.xml');
				if ((string)$xml->version !== $version) {
					throw new RuntimeException('Source version mismatch');
				}
				$fixtureFile = dirname(__DIR__) . '/' . $major . '.php';
				$fixture = require $fixtureFile;
				$parser = new SourceParser($tree);
				$classes = [];
				foreach (array_keys((new LibScanner(dirname(__DIR__, 4) . '/lib'))->classes()) as $class) {
					if (str_starts_with($class, 'OCA\\Collectives\\')) {
						$classes[$class] = $parser->surface($class) ?? throw new RuntimeException('Missing ' . $class);
					}
				}
				if (!$additional) {
					$fixture['classes'] = $classes + $fixture['classes'];
					ksort($fixture['classes']);
					$fixture['collectivesSources'] = $pin;
					$old = file_get_contents($fixtureFile);
					FixtureFile::write($fixtureFile, substr($old, 0, strpos($old, 'return [')), $fixture);
				}
				$methods = [];
				foreach (self::METHODS as $file => $names) {
					$source = file_get_contents($app . '/lib/' . $file);
					foreach ($names as $name) {
						$methods[$file . '::' . $name] = self::method($source, $name);
					}
				}
				$followed = self::followed($archives, $pin, $tree, $app);
				$sqlSources = [];
				foreach ($sqlPins[$major]['files'] as $file => $sha) {
					$sqlSources[$file] = file_get_contents($archives . '/sql-' . $major . '-' . hash('sha256', $file) . '.php');
				}
				$sqlProof = CollectivesSqlProof::build($sqlPins[$major], $sqlSources, $additional);
				$graph = new CollectivesCallGraph($followed, $tree . '/types', $sqlProof['returns']);
				$chains[$case] = ($additional ? ['major' => $major] : []) + ['collectives' => $version, 'sqlProof' => $sqlProof + ['sources' => $sqlSources]];
				foreach (self::CHAINS as $kind => $entries) {
					$reached = $graph->reach($entries);
					CollectivesDiagnostics::check($reached['methods'], $diagnostics);
					$chains[$case][$kind] = ['entries' => $entries, 'unknown' => $reached['unknown'], 'leaves' => $reached['leaves'], 'methods' => $reached['methods']];
				}
				$chains[$case]['proved'] = self::prove((string)$major, $additional ? $version : null, ['server' => $tree, 'circles' => $tree . '/circles', 'ocp' => $tree . '/types',
					'collectives' => $app, 'joomla' => $followed['joomla/'] ?? '']);
				$surface = $additional ? ['major' => $major, 'version' => $version, 'classes' => $classes,
					'returns' => $graph->declaredReturns([...CollectivesSurface::MEMBERS, [CollectivesSurface::SEARCH, 'searchCollective']])] : [];
				$behavior[$additional ? $case : $version] = $surface + ['sha256' => $pin['collectives']['sha256'],
					'nextcloud' => ['min' => (int)$xml->dependencies->nextcloud['min-version'], 'max' => (int)$xml->dependencies->nextcloud['max-version']],
					'methods' => $methods];
				echo 'NC' . $major . ' Collectives ' . $version . ' surfaces and methods generated' . PHP_EOL;
			} finally {
				$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
				foreach ($files as $file) {
					$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
				}
				rmdir($tree);
			}
		}
		ksort($behavior);
		ksort($chains);
		$suffix = $additional ? '-additional' : '';
		file_put_contents(__DIR__ . '/collectives-behavior' . $suffix . '.json', json_encode($behavior, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
		file_put_contents(__DIR__ . '/collectives-read-chains' . $suffix . '.json', json_encode($chains, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
	}

	/**
	 * The trees whose bodies the chains follow: Collectives, the Circles probes it fills, and the libraries its
	 * composer.lock locks for the content search, each verified against its pin.
	 * @param string $archives directory of the pinned archives
	 * @param array<string, mixed> $pin the pin of a major
	 * @param string $tree the working directory of the major
	 * @param string $app the unpacked Collectives
	 * @return array<string, string> followed trees by the prefix their files are reported with
	 */
	private static function followed(string $archives, array $pin, string $tree, string $app): array {
		$roots = ['' => $app . '/lib', 'circles/' => $tree . '/followed/circles'];
		foreach ($pin['circles']['followed'] as $path => $sha) {
			$file = $archives . '/circles-' . $pin['circles']['version'] . '-' . basename($path);
			self::verify($file, $sha);
			@mkdir(dirname($tree . '/followed/circles/' . substr($path, strlen('lib/'))), recursive: true);
			copy($file, $tree . '/followed/circles/' . substr($path, strlen('lib/')));
		}
		CollectivesSourcePins::check((string)file_get_contents($app . '/composer.lock'), $pin);
		foreach ($pin['vendor'] ?? [] as $name => $vendor) {
			$archive = $archives . '/vendor-' . str_replace('/', '-', $name) . '-' . $vendor['reference'] . '.tar.gz';
			self::verify($archive, $vendor['sha256']);
			mkdir($tree . '/vendor/' . $name, recursive: true);
			(new PharData($archive))->extractTo($tree . '/vendor/' . $name);
			$roots[explode('/', $name)[0] . '/'] = glob($tree . '/vendor/' . $name . '/*', GLOB_ONLYDIR)[0] . '/src';
		}
		return $roots;
	}

	/**
	 * Checks every proof of collectives-external-leaves.json that applies to a major against the pinned file it quotes.
	 * @param string $major Nextcloud major
	 * @param string|null $release additional Collectives release to check
	 * @param array<string, string> $roots directory of each proof source
	 * @return list<string> the leaves whose proofs were found, in order
	 */
	private static function prove(string $major, ?string $release, array $roots): array {
		$proved = [];
		foreach (json_decode((string)file_get_contents(__DIR__ . '/collectives-external-leaves.json'), true, 512, JSON_THROW_ON_ERROR) as $leaf => $entry) {
			if (!in_array($major, $entry['majors'], true) && !in_array("$major/$release", $entry['additional'] ?? [], true)) {
				continue;
			}
			foreach ($entry['proof'] as $proof) {
				if ($proof['source'] === 'php-core') {
					CollectivesCoreProof::check($leaf);
				}
				if (!in_array($proof['source'], ['php', 'php-core'], true) && !str_contains((string)@file_get_contents($roots[$proof['source']] . '/' . $proof['file']), $proof['excerpt'])) {
					throw new RuntimeException("NC$major: the proof of $leaf is not in {$proof['source']}:{$proof['file']}");
				}
			}
			$proved[] = $leaf;
		}
		return $proved;
	}

	/**
	 * One native method, copied verbatim from `function` to its closing brace, without running it.
	 * @param string $source PHP source
	 * @param string $name method name
	 * @return string the method
	 */
	public static function method(string $source, string $name): string {
		$tokens = token_get_all($source);
		foreach ($tokens as $i => $token) {
			if (!is_array($token) || $token[0] !== T_FUNCTION) {
				continue;
			}
			$j = $i + 1;
			while (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_WHITESPACE) {
				$j++;
			}
			if (!is_array($tokens[$j] ?? null) || $tokens[$j][1] !== $name) {
				continue;
			}
			$text = '';
			$depth = 0;
			for ($k = $i; $k < count($tokens); $k++) {
				$text .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
				if ($tokens[$k] === '{' || (is_array($tokens[$k]) && $tokens[$k][0] === T_CURLY_OPEN)) {
					$depth++;
				} elseif ($tokens[$k] === '}' && --$depth === 0) {
					return $text;
				}
			}
		}
		throw new RuntimeException('Missing native method ' . $name);
	}

	/**
	 * @param string $path local source
	 * @param string $expected its pinned SHA-256
	 * @return void
	 */
	private static function verify(string $path, string $expected): void {
		if (!is_file($path) || hash_file('sha256', $path) !== $expected) {
			throw new RuntimeException('Source SHA mismatch: ' . $path);
		}
	}
}

if (count($argv) !== 2 && (count($argv) !== 3 || $argv[2] !== '--additional')) {
	throw new RuntimeException('Usage: generate-collectives.php <verified archives> [--additional]');
}
CollectivesFixtureGenerator::run($argv[1], isset($argv[2]));
