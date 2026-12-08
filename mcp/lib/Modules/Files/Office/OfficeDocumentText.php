<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\SpreadsheetTooLarge;

/** The text of an XLSX or XLSM workbook or a PPTX or PPTM presentation, from the bytes of the file, through a safe package. */
final class OfficeDocumentText {
	/** MIME type of Excel workbooks. */
	public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	/** MIME type of PowerPoint presentations. */
	public const PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
	/** MIME type of macro-enabled Excel workbooks: read as text like an XLSX, the macros never read. */
	public const XLSM = 'application/vnd.ms-excel.sheet.macroEnabled.12';
	/** MIME type of macro-enabled PowerPoint presentations: read as text like a PPTX, the macros never read. */
	public const PPTM = 'application/vnd.ms-powerpoint.presentation.macroEnabled.12';

	/** @param OfficePackages $packages opens the package from the bytes */
	public function __construct(private OfficePackages $packages) {
	}

	/**
	 * @param string $name file name
	 * @param string $mime MIME type of the file
	 * @return string|null 'xlsx' for XLSX and XLSM, 'pptx' for PPTX and PPTM, or null for any other file
	 */
	public static function kind(string $name, string $mime): ?string {
		$mime = strtolower($mime);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		// Macro-enabled workbooks and presentations read the same way: only their text, never their VBA project.
		return match (true) {
			in_array($mime, [self::XLSX, strtolower(self::XLSM)], true) || in_array($extension, ['xlsx', 'xlsm'], true) => 'xlsx',
			in_array($mime, [self::PPTX, strtolower(self::PPTM)], true) || in_array($extension, ['pptx', 'pptm'], true) => 'pptx',
			default => null,
		};
	}

	/**
	 * @param string $bytes the whole file, within the read ceiling
	 * @param string $kind 'xlsx' or 'pptx'
	 * @return array{text:string,sheets?:list<array{name:string,range:string|null}>,note?:string} the text, and for a workbook the
	 *         A1 range of each sheet and the note on stored numbers
	 * @throws OfficeRefusal when the file is encrypted, malformed, unsafe or past a ceiling
	 * @throws SpreadsheetTooLarge when a workbook expands past the cell ceiling
	 */
	public function read(string $bytes, string $kind): array {
		$package = $this->packages->open($bytes);
		try {
			$package->assertNoCompatibility(); // any relationship part, read or not, refuses the whole package
			if ($kind === 'xlsx') {
				return XlsxText::extract($package); // its note names the date system of the workbook
			}
			return ['text' => PptxText::extract($package)];
		} finally {
			$package->close();
		}
	}
}
