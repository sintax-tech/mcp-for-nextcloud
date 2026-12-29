<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use XMLReader;

/**
 * What an XLSX makes the spreadsheet library build, counted by streaming its parts before the library opens it. A few bytes
 * can name a million cells: a formatted range of columns, a link over a range or an ignored warning over a range.
 */
final class SheetArchive {
	/** Largest total of the expanded parts, in bytes. */
	public const MAX_EXPANDED = 16 * 1024 * 1024;
	/** Most cells, lines and columns the parts name, of all sheets together. */
	public const MAX_CELLS = 50_000;
	/** Most elements and attributes of all parts, each of which the library keeps in memory. */
	public const MAX_NODES = 400_000;
	/** Cells a format, a formatted piece of text, a comment or a picture counts as, and the ones a whole sheet does. */
	private const STYLED = 4;
	private const SHEET = 100;
	/** Last line and last column of a sheet. */
	private const LAST_ROW = 1_048_576;
	private const LAST_COLUMN = 16_384;

	/** Expanded bytes so far. */
	private int $bytes = 0;
	/** Elements and attributes so far. */
	private int $nodes = 0;
	/** Cells, lines and columns named so far. */
	private int $cells = 0;

	/** Used through {@see self::check()}, once for each file. */
	private function __construct() {
	}

	/** @param string $path XLSX @throws ToolFailure when it is no archive, has unsafe XML or is over a limit */
	public static function check(string $path): void {
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		try {
			$count = new self();
			for ($index = 0; $index < $zip->numFiles; $index++) {
				$count->part((string)$zip->getNameIndex($index), $zip->getFromIndex($index, self::MAX_EXPANDED - $count->bytes + 1));
			}
		} finally {
			$zip->close();
		}
	}

	/** @param string $name part @param string|false $content its bytes, cut right after the limit whatever size the archive declares @throws ToolFailure when it is over a limit or unsafe */
	private function part(string $name, string|false $content): void {
		if ($content === false) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		$this->bytes += strlen($content);
		if ($this->bytes > self::MAX_EXPANDED) {
			throw new ToolFailure(ImportRefusals::tooLarge());
		}
		if (preg_match('/^(\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)?[\s\0]*</', $content) !== 1) {
			return;
		}
		// The library removes the parser errors of drawings; every other part it could not read either.
		if (!$this->elements($content) && !str_ends_with(strtolower($name), '.vml')) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
	}

	/** @param string $content XML @return bool whether it was read to its end @throws ToolFailure when it is over a limit or declares a document type */
	private function elements(string $content): bool {
		$errors = libxml_use_internal_errors(true);
		$reader = new XMLReader();
		try {
			if (!$reader->XML($content, null, LIBXML_NONET)) {
				return false;
			}
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::DOC_TYPE) {
					throw new ToolFailure(ImportRefusals::unreadable());
				}
				if ($reader->nodeType === XMLReader::ELEMENT) {
					$this->nodes += 1 + $reader->attributeCount;
					$this->cells += self::named($reader);
				}
				if ($this->nodes > self::MAX_NODES || $this->cells > self::MAX_CELLS) {
					throw new ToolFailure(ImportRefusals::tooManyCells());
				}
			}
			$error = libxml_get_last_error();
			return $error === false || $error->level !== LIBXML_ERR_FATAL;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($errors);
		}
	}

	/** @param XMLReader $element element @return int cells, lines or columns the library goes through for it, or how many of them its objects take the place of */
	private static function named(XMLReader $element): int {
		return match ($element->localName) {
			'c', 'row' => 1,
			'col' => max(1, min((int)$element->getAttribute('max'), self::LAST_COLUMN) - max((int)$element->getAttribute('min'), 1) + 1),
			'hyperlink' => self::area((string)$element->getAttribute('ref')),
			'ignoredError' => self::area((string)$element->getAttribute('sqref')),
			'xf', 'dxf', 'font', 'fill', 'border', 'r', 'comment', 'oneCellAnchor', 'twoCellAnchor', 'absoluteAnchor' => self::STYLED,
			'sheet' => self::SHEET,
			default => 0,
		};
	}

	/** @param string $ranges ranges separated by spaces, such as "A1:C9 E2" @return int their cells, one for what is no range */
	private static function area(string $ranges): int {
		$cells = 0;
		foreach (preg_split('/[\s,]+/', trim($ranges)) ?: [] as $range) {
			if (preg_match('/^\$?([A-Z]{0,3})\$?(\d{0,7}):\$?([A-Z]{0,3})\$?(\d{0,7})$/i', $range, $edge) !== 1) {
				$cells++;
				continue;
			}
			$columns = ($edge[3] === '' ? self::LAST_COLUMN : self::column($edge[3])) - ($edge[1] === '' ? 1 : self::column($edge[1]));
			$rows = ($edge[4] === '' ? self::LAST_ROW : (int)$edge[4]) - ($edge[2] === '' ? 1 : (int)$edge[2]);
			$cells += (abs($columns) + 1) * (abs($rows) + 1);
		}
		return $cells;
	}

	/** @param string $letters column of a spreadsheet @return int its number, from 1 */
	private static function column(string $letters): int {
		return array_reduce(str_split(strtoupper($letters)), static fn (int $number, string $letter): int => $number * 26 + ord($letter) - 64, 0);
	}
}
