<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxEditBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One whole call of files_office_xlsx_set_cells, from the handler to the JSON the controller sends, measured as the peak
 * resident set size of its own process under memory_limit 128M, the workbook written by another process: the plan and
 * the confirmed write (with its read back) of every shape {@see XlsxEditBudget} weighs, each filled up to the budget,
 * stay under 120 MiB, and the shapes past the budget are refused before the tree is built.
 */
final class XlsxCallMemoryTest extends TestCase {
	/** Peak resident set size of the whole process, PHP included. */
	private const PROCESS_BUDGET = 120 * 1024 * 1024;
	/** Largest JSON one call answers with: previews only, whatever the cells hold. */
	private const MAX_ANSWER = 256 * 1024;
	/** The largest call: every cell, the most text one call takes (checked in {@see self::testTheLargestCallIsTheLargestAdmitted()}). */
	private const LARGEST = ['count' => XlsxCellInput::MAX_CELLS, 'bytes' => 5242];

	public function testTheLargestCallIsTheLargestAdmitted(): void {
		$cells = XlsxCallFixture::cells(self::LARGEST['count'], self::LARGEST['bytes'], 'C');
		self::assertCount(XlsxCellInput::MAX_CELLS, XlsxCellInput::parse($cells));
		// One more byte per cell would pass the most text one call takes.
		self::assertGreaterThan(XlsxCellInput::MAX_BYTES - XlsxCellInput::MAX_CELLS, strlen(implode('', $cells)));
	}

	/** @return iterable<string,array{0:array<string,mixed>,1:bool}> shapes and whether the call is accepted */
	public static function shapes(): iterable {
		yield 'sheet at its own ceilings, parts at theirs' => [['fill' => true, 'rows' => 1000, 'parts' => true], true];
		// Review r4 of bc88a7e42 (combined_60_tables): the workbook at its node ceiling, 60 tables and the relationships at
		// theirs, shared strings near their ceiling; the fixed reserve of the parts fell short by about 1 MiB.
		yield 'combined_60_tables, one cell over shared strings' => [['fill' => true, 'rows' => 1000, 'parts' => true, 'tables' => 60, 'shared' => 5500000, 'column' => 'A'], true];
		yield 'combined_60_tables, largest call over shared strings' => [['fill' => true, 'rows' => 1000, 'parts' => true, 'tables' => 60, 'shared' => 5500000, 'column' => 'A'] + self::LARGEST, true];
		yield 'combined_60_tables, largest call on a package of media' => [['fill' => true, 'rows' => 1000, 'parts' => true, 'tables' => 60, 'media' => 6000000] + self::LARGEST, true];
		yield 'largest call on a package of incompressible media' => [['fill' => true, 'rows' => 1000, 'media' => 7600000] + self::LARGEST, true];
		yield 'largest call on a package of compressible media, parts at their ceilings' => [['fill' => true, 'rows' => 1000, 'media' => 7400000, 'compressible' => true, 'parts' => true] + self::LARGEST, true];
		yield 'largest call over shared strings at their ceiling' => [['fill' => true, 'rows' => 1000, 'shared' => 6000000, 'media' => 1500000, 'column' => 'A'] + self::LARGEST, true];
		yield 'largest call on a sheet of long inline text' => [['fill' => true, 'rows' => 100, 'row' => 'text', 'media' => 3000000] + self::LARGEST, true];
		yield 'one cell on a sheet of 100 thousand merges' => [['fill' => true, 'rows' => 1000, 'row' => 'empty', 'merges' => 100000, 'media' => 4000000, 'compressible' => true], true];
		yield 'largest call on a sheet of 40 thousand merges' => [['fill' => true, 'rows' => 1000, 'row' => 'empty', 'merges' => 40000, 'media' => 3000000, 'compressible' => true] + self::LARGEST, true];
		// Review r3 of 9d0a23b22: 25 thousand rows, 100 thousand merges, 7.3 MiB with media took 138 MiB for one cell.
		yield 'merges of the review, one cell' => [['rows' => 25000, 'row' => 'empty', 'merges' => 100000, 'media' => 7000000, 'compressible' => true], false];
		yield 'merges of the review, largest call' => [['rows' => 25000, 'row' => 'empty', 'merges' => 100000, 'media' => 7000000, 'compressible' => true] + self::LARGEST, false];
	}

	/**
	 * @param array<string,mixed> $shape the workbook and the call, as {@see XlsxCallFixture::write()}
	 * @param bool $accepted whether the call fits the budget
	 */
	#[DataProvider('shapes')]
	public function testTheWholeCallStaysUnder120MiB(array $shape, bool $accepted): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'xlsxcall');
		try {
			$written = json_decode($this->child(['php', '-d', 'memory_limit=-1', __DIR__ . '/xlsx-call-fixture.php', $path, json_encode($shape)]), true);
			self::assertSame($accepted, $written['cost'] <= XlsxEditBudget::MAX_COST, 'the fixture sits on the side of the budget it is meant to');
			file_put_contents($path . '.cells', (string)json_encode(XlsxCallFixture::cells($shape['count'] ?? 1, $shape['bytes'] ?? 1, $shape['column'] ?? 'C')));
			$stored = (string)file_get_contents($path);
			foreach (['plan', 'execute'] as $mode) {
				// Each call starts from the workbook as stored: the write of the previous one is undone.
				file_put_contents($path, $stored);
				[$peak, $answer, $result] = explode(' ', $this->child(['php', '-d', 'memory_limit=128M', __DIR__ . '/xlsx-call-probe.php', $path, $mode, '@' . $path . '.cells']), 3);
				$label = sprintf('%s of %s (cost %.1f MiB)', $mode, json_encode($written), $written['cost'] / 1048576);
				self::assertSame($accepted ? 'ok' : 'edit too large', $accepted ? $result : (str_contains($result, 'needs more memory than one edit may take') ? 'edit too large' : $result), $label);
				self::assertLessThan(self::PROCESS_BUDGET, (int)$peak, sprintf('%s peaked at %.1f MiB', $label, (int)$peak / 1048576));
				self::assertLessThan(self::MAX_ANSWER, (int)$answer, $label . ' answered with too much JSON');
			}
		} finally {
			@unlink($path . '.cells');
			unlink($path);
		}
	}

	/** @param list<string> $command the child process @return string its last line */
	private function child(array $command): string {
		$command[0] = PHP_BINARY;
		$output = [];
		exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $status);
		self::assertSame(0, $status, implode("\n", $output));
		return trim((string)end($output));
	}
}
