<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Scripts\Ci;
use PHPUnit\Framework\TestCase;
/** Report collection names the failed command, preserves diagnostics, and never converts failure into success. */
final class RuntimeReportTest extends TestCase {
	/** @return void Successful collection emits only the captured value. */
	public function testSuccessfulValueHasNoDiagnostic(): void {
		self::assertSame([0, "8.5.11\n", ''], $this->invoke('printf "8.5.11\n"'));
	}
	/** @return void The caller can retain fail-fast while seeing the subcommand and both output streams. */
	public function testFailurePreservesStatusAndNamesTheCommand(): void {
		[$status, $stdout, $stderr] = $this->invoke('printf "partial value\n"; printf "native failure\n" >&2; exit 23');
		self::assertSame(23, $status);
		self::assertSame('', $stdout);
		self::assertStringContainsString('native failure', $stderr);
		self::assertStringContainsString('partial value', $stderr);
		self::assertStringContainsString('Runtime report failed: fake version (exit 23)', $stderr);
	}
	/** @param string $command Synthetic collector without Docker. @return array{int,string,string} Exit status and streams. */
	private function invoke(string $command): array {
		$source = file_get_contents(dirname(__DIR__, 4) . '/tests/Integration/ci/harness.sh');
		$start = strpos($source, 'report_value() {'); self::assertNotFalse($start);
		$end = strpos($source, "\n}\n", $start); self::assertNotFalse($end);
		$function = substr($source, $start, $end + 3 - $start);
		$script = $function . "\nreport_value 'fake version' sh -c " . escapeshellarg($command);
		$process = proc_open(['sh', '-eu', '-c', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process); fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		return [proc_close($process), $stdout, $stderr];
	}
}
