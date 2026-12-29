<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Presentation\XlsxEditingMessages;
use OCA\Mcp\Platform\FileAccess\FileReplacement;

/**
 * Backs files_office_xlsx_set_cells. The registry already requires files.office_edit; files.edit is checked here
 * before the file is touched. The plan and the write run the same checks on the same bytes: the cells, the file
 * (scope, visibility, type policy, ETag, update right) through {@see FileReplacement::inspect()}, then the workbook.
 * The write goes through {@see FileReplacement::replace()} (ETag, lock, backup, version, shared confirmation) exactly
 * once, and the receipt reads the stored file back and compares every cell.
 */
final class XlsxSetCellsHandler {
	/**
	 * @param OfficeEditAccess $access the files.edit check
	 * @param FileReplacement $replacement the guarded replacement of files_replace
	 * @param XlsxSource $source the bytes of the visible workbook
	 * @param XlsxWorkbookEdit $workbooks the edit over those bytes
	 */
	public function __construct(
		private OfficeEditAccess $access,
		private FileReplacement $replacement,
		private XlsxSource $source,
		private XlsxWorkbookEdit $workbooks,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the plan: each cell before and after, the file, the backup and the warnings
	 * @throws ToolFailure when the grant, the cells, the file or the workbook is refused
	 */
	public function plan(array $arguments, string $userId): array {
		[$cells, $file, $edit] = $this->prepare($arguments, $userId, false);
		return ['action' => 'files_office_xlsx_set_cells', 'path' => $file['path'], 'sheet' => $edit['sheet'],
			'count' => count($edit['cells']), 'cells' => array_map(self::visible(...), $edit['cells']), 'etag' => $file['replaces']['etag'],
			'recalculation' => XlsxEditingMessages::recalculation()]
			+ ($edit['macros'] ? ['macros' => XlsxEditingMessages::macrosKept()] : [])
			+ array_diff_key($file, ['path' => true]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the receipt, or the shared-write confirmation
	 * @throws ToolFailure when the grant, the cells, the file, the workbook or the write is refused
	 */
	public function execute(array $arguments, string $userId): array {
		[$cells, $file, $edit] = $this->prepare($arguments, $userId, true);
		$written = $this->replacement->replace($userId, $file['path'], $edit['bytes'], (bool)($arguments['confirm_shared'] ?? false),
			(int)$file['replaces']['fileId'], (string)$file['replaces']['etag']);
		// The shared-write confirmation of SharedWriteGuard: replace() answered it before any copy or write.
		// The new bytes are stored now; the receipt reads the file back without holding them as well.
		unset($edit['bytes']);
		if (($written['requiresConfirmation'] ?? false) === true || !isset($written['outcome'])) {
			return ToolResult::json($written);
		}
		$receipt = ['sheet' => $edit['sheet'], 'count' => count($edit['cells'])] + $written;
		[$rows, $confirmed] = UncertainWriteFailure::after(fn (): array => $this->readBack($userId, $file['path'], $written, $edit, array_column($cells, 0)));
		return ToolResult::json($receipt + ['cells' => $rows, 'confirmed' => $confirmed,
			'recalculation' => XlsxEditingMessages::recalculation(),
			'message' => $confirmed ? XlsxEditingMessages::confirmed(count($rows)) : XlsxEditingMessages::notConfirmed()]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @param bool $rewrite whether to build the new package
	 * @return array{0:list<array{0:XlsxCellRef,1:XlsxCellValue}>,1:array<string,mixed>,2:array<string,mixed>} the cells, the
	 *         inspected file and the edit
	 */
	private function prepare(array $arguments, string $userId, bool $rewrite): array {
		$this->access->assertGranted($userId);
		$cells = XlsxCellInput::parse($arguments['cells'] ?? null);
		$file = $this->replacement->inspect($userId, (string)$arguments['path'], isset($arguments['etag']) ? (string)$arguments['etag'] : null);
		$edit = $this->workbooks->apply(
			$this->source->read($userId, (string)$file['path'], (string)$file['replaces']['etag']),
			(string)$arguments['sheet'], $cells, $rewrite,
		);
		return [$cells, $file, $edit];
	}

	/**
	 * @param array{cell:string,before:array<string,mixed>,after:array<string,mixed>} $cell a cell of the edit
	 * @return array{cell:string,before:array<string,mixed>,after:array<string,mixed>} the cell as a plan or a receipt prints it:
	 *         previews only, never the whole values nor their digests ({@see XlsxCellShown})
	 */
	private static function visible(array $cell): array {
		return ['cell' => $cell['cell'], 'before' => XlsxCellShown::visible($cell['before']), 'after' => XlsxCellShown::visible($cell['after'])];
	}

	/**
	 * Reads the stored workbook back and compares each cell with the value written. Any doubt is "not confirmed".
	 *
	 * @param string $userId authenticated caller
	 * @param string $path normalized path
	 * @param array<string,mixed> $written the replacement receipt
	 * @param array<string,mixed> $edit the edit that was written
	 * @param list<XlsxCellRef> $refs the cells written
	 * @return array{0:list<array<string,mixed>>,1:bool} each cell with what was read back, and whether all match
	 */
	private function readBack(string $userId, string $path, array $written, array $edit, array $refs): array {
		$read = [];
		if (($written['verified'] ?? false) === true && is_string($written['etag'] ?? null)) {
			try {
				$read = $this->workbooks->read($this->source->read($userId, $path, $written['etag']), $edit['sheet'], $refs);
			} catch (\OCA\Mcp\Access\Policy\PolicyUnavailable $e) {
				throw $e;
			} catch (\Throwable) {
				$read = [];
			}
		}
		$confirmed = $read !== [];
		$rows = [];
		foreach ($edit['cells'] as $cell) {
			$back = $read[$cell['cell']] ?? null;
			// Compared whole (kind, length and digest of the full value); only its kind, length and the verdict are printed.
			$matches = $back !== null && $back === $cell['after'];
			$confirmed = $confirmed && $matches;
			$rows[] = self::visible($cell) + ['readBack' => $back === null ? null : ['kind' => $back['kind'], 'length' => $back['length'], 'matches' => $matches]];
		}
		return [$rows, $confirmed];
	}
}
