<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegration.php';

/** Runs only the source-only shell selector, without containers, downloads or changing any installed app. */
final class TablesArchivePinTest extends TestCase {
	/** @return void Default cell pins remain unchanged, while only NC35 accepts the explicit archives. */
	public function testDefaultsAndArchiveOptInAreBounded(): void {
		foreach ([34 => 'v2.2.2', 35 => 'v2.3.2'] as $major => $pin) {
			[$status, $output] = $this->select($major, '');
			self::assertSame(0, $status);
			self::assertStringStartsWith($pin . ' ', $output);
		}
		foreach (['2.4.0', '2.5.0'] as $version) {
			$archive = '/synthetic/tables-v' . $version . '.tar.gz';
			foreach ([34, 36] as $major) {
				[$status, $output] = $this->select($major, $archive);
				self::assertNotSame(0, $status);
				self::assertSame('', $output);
			}
			[$status, $output] = $this->select(35, $archive);
			self::assertSame(0, $status);
			$fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/tables/tables-' . $version . '.json'), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame('v' . $version . ' ' . $fixture['archiveSha256'], $output);
		}
	}

	/** @return void The workflow asks for 2.5.0 in one NC35 cell by its version, with the same pin and nothing else. */
	public function testTheWorkflowSelectsAPinnedRelease(): void {
		$archive = $this->select(35, '/synthetic/tables-v2.5.0.tar.gz');
		self::assertSame($archive, $this->select(35, '', '2.5.0'));
		foreach ([[34, '2.5.0'], [35, '2.5.1'], [35, 'v2.5.0']] as [$major, $release]) {
			[$status, $output] = $this->select($major, '', $release);
			self::assertNotSame(0, $status);
			self::assertSame('', $output);
		}
		$workflow = (string)file_get_contents(__DIR__ . '/../../../../../.github/workflows/integration.yml');
		self::assertStringContainsString("MCP_IT_TABLES_RELEASE: \${{ matrix.cell.nc == '35' && matrix.cell.db == 'mariadb' && matrix.mode == 'fresh' && '2.5.0' || '' }}\n", $workflow);
		self::assertSame('nc35-mariadb-fresh', PhpunitIntegration::TABLES_250);
		foreach (array_keys(PhpunitIntegration::cells()) as $cell) {
			$skips = preg_grep('/\\\\Tables\\\\/', PhpunitIntegration::expectedSkips($cell));
			self::assertCount($cell === PhpunitIntegration::TABLES_250 || str_ends_with($cell, '-v1.5.0') ? 0 : 3, $skips, $cell);
		}
	}

	/**
	 * @param int $major Disposable cell major.
	 * @param string $archive Developer opt-in path, never opened by the selector.
	 * @param string $release Version the workflow asks for.
	 * @return array{int,string} Exit status and selected release/hash.
	 */
	private function select(int $major, string $archive, string $release = ''): array {
		$script = __DIR__ . '/../../../Integration/ci/tables/release.sh';
		$process = proc_open(['/bin/sh', '-c', '. "$1"; pin_release || exit 1; printf "%s %s" "$TABLES_TAG" "$TABLES_SHA"', 'tables-pin-test', $script],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['MCP_IT_NC' => (string)$major, 'MCP_IT_TABLES_ARCHIVE' => $archive, 'MCP_IT_TABLES_RELEASE' => $release]);
		self::assertIsResource($process);
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		return [proc_close($process), $output];
	}
}
