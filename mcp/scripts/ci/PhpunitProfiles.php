<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

require_once __DIR__ . '/PhpunitPartitions.php';

/** Explicit startup profiles for the same complete PHPUnit inventory. */
final class PhpunitProfiles {
	/** @var list<string> Frozen flows whose dates were recorded without intl. */
	private const ORACLE = [
		'CalendarEffectsContractTest::testCreationOfAnEvent',
		'CalendarCancellationEffectsContractTest::testCancellingOneOccurrence',
		'CalendarWritesEffectsContractTest::testMovingAnEvent',
		'CalendarWritesEffectsContractTest::testDeletingAnEvent',
		'CalendarWritesEffectsContractTest::testTransferringAnEvent',
		'TasksEffectsContractTest::testCreationOfATask',
		'TasksWritesEffectsContractTest::testCompletionOfATask',
	];
	/** @var list<string> Recordings whose request-body limit is part of their frozen output. */
	private const RECORDINGS = [
		'AdminSettingsEffectsContractTest::testCheckoutLimit',
		'FilesUploadRestoreEffectsContractTest::testUploadAndTheCreateRoute',
	];

	/**
	 * @param bool $sharded Whether to split dev and supported for the GitHub matrix.
	 * @return array<string,string> Complementary PHPUnit filters, evaluated again against actual JUnit output.
	 */
	public static function filters(bool $sharded = false): array {
		$prefix = 'OCA\\Mcp\\Tests\\Unit\\Contract\\EffectContracts\\';
		$methods = static fn (array $names): string => '(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($prefix . $name, '~'), $names)) . ')(?:$| with data set )';
		$oracle = $methods(self::ORACLE);
		$recordings = $methods(self::RECORDINGS);
		$unit = 'OCA\\Mcp\\Tests\\Unit\\';
		$devNamespace = $unit . 'Scripts\\Dev\\';
		$dev = preg_quote($devNamespace, '~');
		$supported = '(?!(?:' . $oracle . '|' . $recordings . '|' . $dev . '))';
		$profiles = ['oracle' => '~^' . $oracle . '~', 'recordings' => '~^' . $recordings . '~'];
		if (!$sharded) {
			return $profiles + ['dev' => '~^' . $dev . '~', 'supported' => '~^' . $supported . '~'];
		}
		// R4 alone took 9:15 in the 8.5 CI baseline. New dev classes go into dev-rest.
		$r4 = preg_quote($devNamespace . 'MoveEquivalenceR4RepositoryTest::', '~');
		return $profiles + [
			'dev-r4' => '~^' . $r4 . '~',
			'dev-rest' => '~^(?!' . $r4 . ')' . $dev . '~',
		] + PhpunitPartitions::directories($unit, ['supported-modules' => ['Modules', 'Access']], 'supported-rest', $supported);
	}

	/** @return array<string,list<string>> Profiles run concurrently by each CI job for one PHP version. */
	public static function groups(): array {
		return [
			'dev-r4' => ['dev-r4'],
			'dev-rest' => ['dev-rest'],
			'supported' => ['oracle', 'recordings', 'supported-modules', 'supported-rest'],
		];
	}

	/**
	 * Rejects stale explicit selectors and unexpected expansion of the frozen partitions.
	 * @param list<string> $inventory Official class and method names including dataset suffixes.
	 * @return void
	 */
	public static function assertExplicitInventory(array $inventory): void {
		$prefix = 'OCA\\Mcp\\Tests\\Unit\\Contract\\EffectContracts\\';
		foreach (['oracle' => [self::ORACLE, 7], 'recordings' => [self::RECORDINGS, 2]] as $profile => [$names, $expected]) {
			$total = 0;
			foreach ($names as $name) {
				$pattern = '~^' . preg_quote($prefix . $name, '~') . '(?:$| with data set )~';
				$count = count(array_filter($inventory, static fn (string $id): bool => preg_match($pattern, $id) === 1));
				if ($count === 0) { throw new \RuntimeException('Missing explicit PHPUnit selector: ' . $name); }
				$total += $count;
			}
			if ($total !== $expected) { throw new \RuntimeException($profile . ': expected exactly ' . $expected . ' inventory identities, got ' . $total); }
		}
	}

	/**
	 * Preserves the repository configuration while making relative paths absolute and bounding each process at 2 GiB.
	 * @param string $app App directory.
	 * @param string $work Disposable report directory.
	 * @return void
	 */
	public static function configure(string $app, string $work): void {
		$xml = simplexml_load_file($app . '/phpunit.xml');
		if ($xml === false) { throw new \RuntimeException('Cannot read PHPUnit configuration'); }
		$xml['bootstrap'] = $app . '/' . $xml['bootstrap'];
		$xml['cacheDirectory'] = $work . '/cache';
		foreach ($xml->xpath('//directory|//exclude|//file') as $path) { $path[0] = $app . '/' . (string)$path; }
		foreach ($xml->xpath('//php/ini[@name="memory_limit"]') as $ini) { $ini['value'] = '2G'; }
		if (!$xml->asXML($work . '/phpunit.xml')) { throw new \RuntimeException('Cannot write PHPUnit configuration'); }
		$scan = $work . '/without-intl';
		if (is_dir($scan)) {
			foreach (new \FilesystemIterator($scan) as $entry) {
				if (!$entry->isFile() || !unlink($entry->getPathname())) { throw new \RuntimeException('Cannot clean ini scan directory'); }
			}
		} elseif (!mkdir($scan)) { throw new \RuntimeException('Cannot create ini scan directory'); }
		foreach (array_filter(array_map('trim', explode(',', php_ini_scanned_files() ?: ''))) as $i => $path) {
			$ini = (string)file_get_contents($path);
			$ini = (string)preg_replace('~^\h*extension\h*=\h*["\x27]?(?:[^\s"\x27]*/)?(?:php_)?intl(?:\.so|\.dll)?["\x27]?\h*(?:;[^\n]*)?$~mi', '; intl disabled only for the frozen oracle', $ini);
			file_put_contents(sprintf('%s/without-intl/%03d.ini', $work, $i), $ini);
		}
	}

	/**
	 * Runs one isolated profile; the canonical wrapper also checks that intl was actually disabled.
	 * @param string $app App directory.
	 * @param string $work Disposable report directory.
	 * @param string $profile Explicit profile name.
	 * @return int Exact PHPUnit or wrapper status.
	 */
	public static function run(string $app, string $work, string $profile): int {
		return proc_close(self::startProfile($app, $work, $profile, [STDIN, STDOUT, STDERR]));
	}

	/**
	 * Runs the job's profiles in separate PHP processes and waits for each result.
	 * @param string $app App directory.
	 * @param string $work Disposable report directory.
	 * @param string $group Workflow group.
	 * @return int First nonzero exit status or zero if all profiles succeed.
	 */
	public static function runGroup(string $app, string $work, string $group): int {
		$profiles = self::groups()[$group] ?? throw new \RuntimeException('Unknown PHPUnit group: ' . $group);
		if (count($profiles) === 1) {
			return self::run($app, $work, $profiles[0]);
		}
		$processes = [];
		$status = 0;
		try {
			foreach ($profiles as $profile) {
				$processes[$profile] = self::startProfile($app, $work, $profile, [
					STDIN, ['file', $work . '/' . $profile . '.log', 'w'], ['redirect', 1],
				]);
			}
		} finally {
			foreach ($processes as $profile => $process) {
				$exit = proc_close($process);
				echo "\n--- PHPUnit $profile (exit $exit) ---\n";
				readfile($work . '/' . $profile . '.log');
				if ($status === 0) {
					$status = $exit;
				}
			}
		}
		return $status;
	}

	/**
	 * Starts one profile with its own startup limits and report.
	 * @param string $app App directory.
	 * @param string $work Disposable report directory.
	 * @param string $profile PHPUnit profile.
	 * @param array $descriptors Child process input, output and error streams.
	 * @return resource Started PHPUnit process.
	 */
	private static function startProfile(string $app, string $work, string $profile, array $descriptors) {
		$filter = self::filters()[$profile] ?? self::filters(sharded: true)[$profile] ?? throw new \RuntimeException('Unknown PHPUnit profile');
		$environment = getenv();
		$php = [PHP_BINARY, '-d', 'opcache.enable_cli=1'];
		if (PHP_VERSION_ID < 80400) {
			// The setup-php tracing JIT is a suspected trigger for the PHP 8.2 and 8.3 CI crashes.
			array_push($php, '-d', 'opcache.jit=disable');
		}
		if ($profile === 'oracle') {
			$environment['PHP_INI_SCAN_DIR'] = $work . '/without-intl';
			$command = [...$php, $app . '/tests/Unit/Contract/Oracle/OracleUnitRunner.php'];
		} else {
			foreach (['intl', 'gd', 'zip', 'mbstring', 'pdo_sqlite'] as $extension) {
				if (!extension_loaded($extension)) { throw new \RuntimeException('Missing extension: ' . $extension); }
			}
			$limit = $profile === 'recordings' ? '8M' : '50M';
			$command = [...$php, '-d', 'post_max_size=' . $limit, '-d', 'upload_max_filesize=' . $limit, $app . '/vendor/bin/phpunit',
				'-c', $work . '/phpunit.xml', '--do-not-cache-result'];
		}
		if (str_starts_with($profile, 'dev') && !function_exists('pcntl_alarm')) {
			fwrite(STDERR, "Warning: pcntl is unavailable; dev test timeouts are disabled.\n");
		}
		array_push($command, '--filter', $filter, '--cache-directory', $work . '/cache/' . $profile,
			'--log-junit', $work . '/' . $profile . '.xml');
		if (str_starts_with($profile, 'supported')) {
			array_push($command, '--log-events-text', $work . '/' . $profile . '.events.txt');
		}
		$process = proc_open($command, $descriptors, $pipes, null, $environment);
		if (!is_resource($process)) {
			throw new \RuntimeException('Cannot start PHPUnit profile: ' . $profile);
		}
		return $process;
	}

	/**
	 * Streams a child process without a shell or pipe buffering; preserves inherited environment by default.
	 * @param list<string> $command Executable and arguments.
	 * @param array<string,string>|null $environment Child environment.
	 * @return int Child exit status.
	 */
	public static function execute(array $command, ?array $environment = null): int {
		$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, $environment);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start PHP process'); }
		return proc_close($process);
	}
}
