<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * The ceilings of a worksheet this editor holds as a tree. libxml allocates the tree outside PHP's memory_limit, so
 * the cost is bounded before the tree is built: the bytes of the part, then its rows, cells and elements, counted by
 * streaming and stopped at the first ceiling passed. Measured with the real resident set size (macOS, PHP 8.5): about
 * 0.5 KiB per row and 0.65 KiB per cell, so a sheet at these ceilings costs about 120 MiB to edit. A larger sheet is
 * edited in the Nextcloud editor.
 */
final class XlsxSheetSize {
	/** Largest worksheet part, before and after the edit, in bytes. */
	public const MAX_BYTES = 6 * 1024 * 1024;
	/** Most rows of a worksheet. */
	public const MAX_ROWS = 50000;
	/** Most cells of a worksheet. */
	public const MAX_CELLS = 150000;
	/** Most elements of a worksheet, every kind counted (rich text runs and formatting included). */
	public const MAX_ELEMENTS = 400000;

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the worksheet part as stored
	 * @param string $name the sheet name, for the refusal
	 * @throws XlsxRefusal when the part passes a ceiling
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when the part is unsafe
	 */
	public static function assertEditable(string $xml, string $name): void {
		if (strlen($xml) > self::MAX_BYTES) {
			throw new XlsxRefusal(XlsxRefusal::SHEET_TOO_LARGE, $name);
		}
		$within = OfficeXml::stream($xml, static function (XMLReader $reader): bool {
			$rows = $cells = $elements = 0;
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				$elements++;
				if ($reader->namespaceURI === XlsxWorkbook::MAIN) {
					$rows += $reader->localName === 'row' ? 1 : 0;
					$cells += $reader->localName === 'c' ? 1 : 0;
				}
				if ($rows > self::MAX_ROWS || $cells > self::MAX_CELLS || $elements > self::MAX_ELEMENTS) {
					return false;
				}
			}
			return true;
		});
		if (!$within) {
			throw new XlsxRefusal(XlsxRefusal::SHEET_TOO_LARGE, $name);
		}
	}

	/**
	 * @param string $xml the worksheet the edit would write
	 * @param string $name the sheet name, for the refusal
	 * @throws XlsxRefusal when it would pass the byte ceiling, which the next edit and the receipt read back by
	 */
	public static function assertResult(string $xml, string $name): void {
		if (strlen($xml) > self::MAX_BYTES) {
			throw new XlsxRefusal(XlsxRefusal::RESULT_TOO_LARGE, $name);
		}
	}
}
