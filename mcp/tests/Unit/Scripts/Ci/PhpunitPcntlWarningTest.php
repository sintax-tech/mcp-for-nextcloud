<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the partition parent and real isolated PHPUnit children with the installed runtime and without pcntl. */
final class PhpunitPcntlWarningTest extends TestCase {
	/** @var string Disposable app entry points and PHP startup configuration. */
	private string $work;

	/** @return void Allocate only this test's temporary files. */
	protected function setUp(): void {
		$this->work = sys_get_temp_dir() . '/mcp-pcntl-warning-' . bin2hex(random_bytes(6));
		mkdir($this->work);
	}

	/** @return void Remove this test's files, including its isolated process fixture. */
	protected function tearDown(): void {
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->work);
	}

	/** @return iterable<string,array{string,bool,int}> Partition, whether to disable pcntl, and child exit status. */
	public static function profiles(): iterable {
		foreach (['oracle', 'recordings', 'dev', 'supported'] as $profile) {
			foreach ([false, true] as $disabled) {
				foreach ([0, 7] as $status) {
					yield "$profile disabled=$disabled exit=$status" => [$profile, $disabled, $status];
				}
			}
		}
	}

	/**
	 * Only the dev parent emits one warning; child bootstrap output and exit status stay intact in every partition.
	 * @param string $profile Existing partition name.
	 * @param bool $disabled Disable the installed pcntl function through PHP startup configuration.
	 * @param int $status Exact exit status the partition child must retain.
	 * @return void
	 */
	#[DataProvider('profiles')]
	public function testOnlyTheDevParentWarnsWithoutPcntl(string $profile, bool $disabled, int $status): void {
		$app = $this->work . '/app';
		mkdir($app . '/vendor/bin', recursive: true);
		mkdir($app . '/tests/Unit/Contract/Oracle', recursive: true);
		$bootstrap = var_export(dirname(__DIR__, 3) . '/bootstrap.php', true);
		$child = '<?php require ' . $bootstrap . '; echo "child pcntl=", (int)function_exists("pcntl_alarm"), "\n"; exit(' . $status . ');';
		file_put_contents($app . '/vendor/bin/phpunit', $child);
		file_put_contents($app . '/tests/Unit/Contract/Oracle/OracleUnitRunner.php', $child);
		$parent = 'require ' . var_export(dirname(__DIR__, 4) . '/scripts/ci/PhpunitProfiles.php', true)
			. '; exit(\OCA\Mcp\Scripts\Ci\PhpunitProfiles::run(' . var_export($app, true) . ', '
			. var_export($this->work, true) . ', ' . var_export($profile, true) . '));';
		[$exit, $stdout, $stderr] = $this->execute([PHP_BINARY, '-r', $parent], $disabled);
		$available = !$disabled && function_exists('pcntl_alarm');
		self::assertSame($status, $exit, $stderr);
		self::assertSame('child pcntl=' . (int)$available . "\n", $stdout);
		self::assertSame($profile === 'dev' && !$available
			? "Warning: pcntl is unavailable; dev test timeouts are disabled.\n" : '', $stderr);
	}

	/** @return iterable<string,array{bool}> Installed runtime and the same runtime with pcntl disabled. */
	public static function pcntlModes(): iterable {
		yield 'installed runtime' => [false];
		yield 'pcntl disabled' => [true];
	}

	/**
	 * The standard PHPUnit runner can bootstrap an isolated child without contaminating its stderr.
	 * @param bool $disabled Disable pcntl in the parent and inherited child startup configuration.
	 * @return void
	 */
	#[DataProvider('pcntlModes')]
	public function testRealIsolatedPhpunitChildrenKeepStderrClean(bool $disabled): void {
		$fixture = $this->work . '/PcntlBootstrapProbeTest.php';
		$available = !$disabled && function_exists('pcntl_alarm');
		file_put_contents($fixture, '<?php final class PcntlBootstrapProbeTest extends \PHPUnit\Framework\TestCase {'
			. 'public function testInheritedRuntime(): void { self::assertSame(' . var_export($available, true) . ', function_exists("pcntl_alarm")); }}');
		$app = dirname(__DIR__, 4);
		[$exit, $stdout, $stderr] = $this->execute([PHP_BINARY, $app . '/vendor/bin/phpunit', '-c', $app . '/phpunit.xml',
			'--do-not-cache-result', '--process-isolation', $fixture], $disabled);
		self::assertSame(0, $exit, $stdout . $stderr);
		self::assertStringContainsString('OK (1 test, 1 assertion)', $stdout);
		self::assertSame('', $stderr);
	}

	/**
	 * Keep all standard extensions while disabling only pcntl_alarm, without requiring a specially built runtime.
	 * @param list<string> $command PHP command and arguments.
	 * @param bool $disabled Whether parent and children should lack the alarm function.
	 * @return array{int,string,string} Exit status, stdout and stderr.
	 */
	private function execute(array $command, bool $disabled): array {
		$environment = getenv();
		$configs = array_filter(array_map('trim', explode(',', php_ini_scanned_files() ?: '')));
		if ($disabled) {
			$scan = $this->work . '/ini';
			mkdir($scan);
			foreach ($configs as $i => $path) {
				copy($path, sprintf('%s/%03d.ini', $scan, $i));
			}
			file_put_contents($scan . '/999-disable-pcntl.ini', 'disable_functions=' . ini_get('disable_functions') . ',pcntl_alarm' . "\n");
			$environment['PHP_INI_SCAN_DIR'] = $scan;
			$configs = glob($scan . '/*.ini');
		}
		// The oracle normally uses its own scan directory; retain this test's exact runtime in the dummy oracle child.
		mkdir($this->work . '/without-intl');
		foreach ($configs as $i => $path) {
			copy($path, sprintf('%s/without-intl/%03d.ini', $this->work, $i));
		}
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
		self::assertIsResource($process);
		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		return [proc_close($process), (string)$stdout, (string)$stderr];
	}
}
