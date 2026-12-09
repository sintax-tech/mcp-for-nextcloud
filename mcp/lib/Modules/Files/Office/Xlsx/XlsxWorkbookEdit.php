<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Presentation\XlsxEditingMessages;

/**
 * One cell edit over the bytes of a workbook: opens the package within its ceilings, refuses a signed or shared
 * workbook, applies the cells ({@see XlsxCellEdits}) and, for the write, rebuilds the package with only the worksheet
 * and the workbook part replaced. Every deliberate refusal becomes a {@see ToolFailure} with its own message.
 */
final class XlsxWorkbookEdit {
	/**
	 * Largest workbook file this editor changes, before and after the edit, in bytes. The file is held while it is
	 * rewritten, next to the new one; it weighs in {@see XlsxEditBudget} with the sheet and the values of the call.
	 */
	public const MAX_PACKAGE_BYTES = 8 * 1024 * 1024;

	/** @param OfficePackages $packages opens and rewrites OOXML packages */
	public function __construct(private OfficePackages $packages) {
	}

	/**
	 * @param int $bytes measured or reported archive size
	 * @return void
	 * @throws ToolFailure when the package exceeds the editing ceiling
	 */
	public static function assertPackageSize(int $bytes): void {
		if ($bytes > self::MAX_PACKAGE_BYTES) {
			throw new ToolFailure(XlsxEditingMessages::refusal(XlsxRefusal::WORKBOOK_TOO_LARGE, ''));
		}
	}

	/**
	 * @param string $bytes the workbook as stored
	 * @param string $sheet the sheet name the caller gave
	 * @param list<array{0:XlsxCellRef,1:XlsxCellValue}> $cells cells and values
	 * @param bool $rewrite whether to build the new package bytes too
	 * @return array{sheet:string,cells:list<array{cell:string,before:array{kind:string,value:string,length:int,truncated:bool,digest:string},after:array{kind:string,value:string,length:int,truncated:bool,digest:string}}>,macros:bool,bytes?:string}
	 * @throws ToolFailure when the workbook, the sheet or a cell is refused
	 */
	public function apply(string $bytes, string $sheet, array $cells, bool $rewrite): array {
		self::assertPackageSize(strlen($bytes));
		$budget = XlsxEditBudget::of(strlen($bytes), $cells);
		$package = $this->open($bytes);
		unset($bytes); // The open package owns a temporary copy.
		return $this->within($package, function (OfficePackage $package) use ($sheet, $cells, $rewrite, $budget): array {
			if ($package->signed()) {
				throw new XlsxRefusal(XlsxRefusal::SIGNED);
			}
			foreach ($package->entries() as $entry) {
				if (str_starts_with(strtolower($entry['name']), 'xl/revisions/')) {
					throw new XlsxRefusal(XlsxRefusal::SHARED_WORKBOOK);
				}
			}
			$edit = XlsxCellEdits::apply($package, $sheet, $cells, $budget);
			$out = ['sheet' => $edit['sheet'], 'cells' => $edit['cells'], 'macros' => $package->macros()];
			// The plan builds the new package too: its size is part of what the edit may cost, and the receipt reads it.
			$written = $this->packages->rewrite($package, $edit['changes']);
			unset($edit);
			if (strlen($written) > self::MAX_PACKAGE_BYTES) {
				throw new XlsxRefusal(XlsxRefusal::WORKBOOK_TOO_LARGE);
			}
			return $rewrite ? $out + ['bytes' => $written] : $out;
		});
	}

	/**
	 * @param string $bytes the workbook as read back after the write
	 * @param string $sheet the sheet name as stored
	 * @param list<XlsxCellRef> $refs the cells written
	 * @return array<string,array{kind:string,value:string,length:int,truncated:bool,digest:string}> what each cell stores now
	 * @throws ToolFailure when the workbook can no longer be read
	 */
	public function read(string $bytes, string $sheet, array $refs): array {
		$package = $this->open($bytes);
		unset($bytes);
		return $this->within($package, static fn (OfficePackage $package): array => XlsxCellEdits::read($package, $sheet, $refs));
	}

	/**
	 * @param string $bytes the workbook
	 * @return OfficePackage the open workbook
	 * @throws ToolFailure when the package cannot be opened
	 */
	private function open(string $bytes): OfficePackage {
		try {
			return $this->packages->open($bytes);
		} catch (OfficeRefusal $refusal) {
			throw new ToolFailure(XlsxEditingMessages::package($refusal->reason));
		}
	}

	/**
	 * @template T
	 * @param OfficePackage $package the open workbook
	 * @param callable(OfficePackage):T $work what to do with the open package
	 * @return T
	 * @throws ToolFailure for every deliberate refusal
	 */
	private function within(OfficePackage $package, callable $work): mixed {
		try {
			// Markup compatibility in any relationship part refuses the whole package, as files_read does.
			$package->assertNoCompatibility();
			return $work($package);
		} catch (OfficeRefusal $refusal) {
			throw new ToolFailure(XlsxEditingMessages::package($refusal->reason));
		} catch (XlsxRefusal $refusal) {
			throw new ToolFailure(XlsxEditingMessages::refusal($refusal->reason, $refusal->where));
		} finally {
			$package->close();
		}
	}
}
