<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A cell without the Tables it was asked for fails, instead of passing with every Tables test skipped. The engine and the downloads are stand-ins. */
final class TablesProvisioningTest extends TestCase {
	private const CI = __DIR__ . '/../../../Integration/ci/';

	private string $folder;

	/** @return void a docker that only writes down its calls, and a curl that never downloads */
	protected function setUp(): void {
		$this->folder = sys_get_temp_dir() . '/mcp-tables-cell-' . bin2hex(random_bytes(6));
		mkdir($this->folder . '/bin', 0700, true);
		mkdir($this->folder . '/mcp-it/artifacts', 0700, true);
		foreach (['docker' => 'echo "$@" >> "$RUNNER_TEMP/docker.log"', 'curl' => 'exit 22', 'colima' => 'exit 1'] as $name => $body) {
			file_put_contents("$this->folder/bin/$name", "#!/bin/sh\n$body\n");
			chmod("$this->folder/bin/$name", 0700);
		}
	}

	/** @return void removes the folder of the test */
	protected function tearDown(): void {
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->folder);
	}

	/** @return iterable<string, array{list<string>, string, string}> command, server major and release asked for */
	public static function unknownReleases(): iterable {
		foreach ([['35', '2.3.2'], ['35', 'v2.5.0'], ['34', '2.5.0']] as [$major, $release]) {
			yield "run-local, NC$major, $release" => [['run-local.sh', $major, 'mariadb', 'fresh'], $major, $release];
			foreach (['packages', 'provision', 'test'] as $step) {
				yield "$step, NC$major, $release" => [['harness.sh', $step], $major, $release];
			}
		}
	}

	/** @param list<string> $command script and arguments @param string $major server major @param string $release release asked for @return void it ends before anything is started, with the reason */
	#[DataProvider('unknownReleases')]
	public function testAnUnknownReleaseEndsTheRunAtOnce(array $command, string $major, string $release): void {
		foreach (['0', '1'] as $tables) {
			[$status, $out] = $this->execute($command, ['MCP_IT_NC' => $major, 'MCP_IT_WITH_TABLES' => $tables, 'MCP_IT_TABLES_RELEASE' => $release]);
			self::assertNotSame(0, $status, $out);
			self::assertStringContainsString('MCP_IT_TABLES_RELEASE', $out);
			self::assertFileDoesNotExist($this->folder . '/docker.log');
			self::assertFileDoesNotExist($this->folder . '/mcp-it/provision-failures');
		}
	}

	/** @return void every part is tried, but only a Tables that is missing ends the cell */
	public function testAFailedTablesProvisioningEndsTheCell(): void {
		foreach (['', '2.5.0'] as $release) {
			[$status, $out] = $this->execute(['harness.sh', 'provision'], ['MCP_IT_WITH_TABLES' => '1', 'MCP_IT_TABLES_RELEASE' => $release]);
			self::assertNotSame(0, $status, $out);
			self::assertStringContainsString('tables: FAILED', $out);
			self::assertStringContainsString('Tables was not provisioned', $out);
			self::assertStringContainsString('activity: provisioned', $out);
		}
		[$status, $out] = $this->execute(['harness.sh', 'provision'], ['MCP_IT_WITH_TABLES' => '0']);
		self::assertSame(0, $status, $out);
		self::assertStringContainsString('notes: FAILED', $out, 'left to ProvisioningTest');
	}

	/** @param list<string> $command script and arguments @param array<string, string> $environment of the cell @return array{int, string} exit status and output */
	private function execute(array $command, array $environment): array {
		$command[0] = self::CI . $command[0];
		$output = $this->folder . '/output';
		$process = proc_open(['/bin/sh', ...$command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes, null,
			$environment + ['PATH' => $this->folder . '/bin:' . getenv('PATH'), 'HOME' => $this->folder, 'RUNNER_TEMP' => $this->folder, 'MCP_IT_LOCAL' => '1', 'MCP_IT_NC' => '35',
				'MCP_IT_NC_IMAGE' => 'none', 'MCP_IT_DB' => 'mariadb', 'MCP_IT_MODE' => 'fresh', 'MCP_IT_WITH_DECK' => '0']);
		self::assertIsResource($process);
		$status = proc_close($process);
		return [$status, (string)file_get_contents($output)];
	}
}
