<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxEditBudget;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxRefusal;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/** The single cost model of a cell edit: every part of the call adds to one sum, and a call past it is refused. */
final class XlsxEditBudgetTest extends TestCase {
	public function testEveryPartOfTheCallAddsToOneSum(): void {
		$one = XlsxEditBudget::of(1000, XlsxCellInput::parse(['A1' => 'x']));
		$base = $one->cost(1000, 100, 0);
		self::assertSame($base + XlsxEditBudget::PACKAGE_WEIGHT * 1000, XlsxEditBudget::of(2000, XlsxCellInput::parse(['A1' => 'x']))->cost(1000, 100, 0));
		self::assertSame($base + XlsxEditBudget::INPUT_WEIGHT * 9, XlsxEditBudget::of(1000, XlsxCellInput::parse(['A1' => 'xxxxxxxxxx']))->cost(1000, 100, 0));
		self::assertSame($base + XlsxEditBudget::NODE_WEIGHT * 50, $one->cost(1000, 150, 0), 'every node, merged ranges among them, weighs');
		self::assertSame($base + XlsxEditBudget::SHEET_BYTE_WEIGHT * 1000, $one->cost(2000, 100, 0));
		// The shared strings are read before the tree is built: the larger of the two moments counts.
		self::assertSame($base, $one->cost(1000, 100, 1000));
		self::assertGreaterThan($base, $one->cost(1000, 100, 2000000));
		// Review r4: the workbook part weighs by its own bytes and nodes, on top of the fixed reserve of the other parts.
		self::assertSame($base + XlsxEditBudget::SHEET_BYTE_WEIGHT * 1000 + XlsxEditBudget::NODE_WEIGHT * 100000, $one->withWorkbook(1000, 100000)->cost(1000, 100, 0));
	}

	public function testACallPastTheBudgetIsRefusedWithItsOwnReason(): void {
		$budget = XlsxEditBudget::of(XlsxWorkbookEdit::MAX_PACKAGE_BYTES, XlsxCellInput::parse(['A1' => 'x']));
		$budget->assertFits(1000, 1000, 0, 'Plan');
		try {
			$budget->assertFits(3 * 1024 * 1024, 250000, 0, 'Plan');
			self::fail('admitted');
		} catch (XlsxRefusal $refusal) {
			self::assertSame([XlsxRefusal::EDIT_TOO_LARGE, 'Plan'], [$refusal->reason, $refusal->where]);
		}
	}

	public function testTheEditorRefusesASheetOfManyMergesBeforeTheTree(): void {
		// Review r3 of 9d0a23b22 (25 thousand rows, 100 thousand merges, a 7 MiB file): merged ranges are nodes of the tree and
		// weigh with the file and the values.
		$rows = '<row r="1"><c r="A1"><v>1</v></c></row>';
		for ($r = 2; $r <= 25000; $r++) {
			$rows .= '<row r="' . $r . '"/>';
		}
		$merges = '';
		for ($i = 1; $i <= 100000; $i++) {
			$merges .= '<mergeCell ref="D' . $i . ':E' . $i . '"/>';
		}
		$bytes = XlsxEditFixture::xlsx(['Plan' => XlsxEditFixture::sheet($rows, '<dimension ref="A1:E2"/>', '<mergeCells>' . $merges . '</mergeCells>')],
			[], ['docProps/thumbnail.png' => random_bytes(6 * 1024 * 1024)]);
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsx'));
		$this->expectExceptionMessage('needs more memory than one edit may take on the server');
		(new XlsxWorkbookEdit(new OfficePackages($temp)))->apply($bytes, 'Plan', XlsxCellInput::parse(['A1' => 'x']), false);
	}
}
