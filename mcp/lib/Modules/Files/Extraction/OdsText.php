<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Michael Heuer <michael@michael-heuer.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

/**
 * Turns the content.xml of an OpenDocument spreadsheet into plain text: one `## <sheet>` heading per sheet,
 * one line per row and a tab between cells.
 *
 * Calc stores formatting that reaches the end of a sheet as repeated empty cells and rows
 * (`table:number-columns-repeated`, `table:number-rows-repeated`, up to 16384 columns and 1048576 rows).
 * Trailing empty cells of a row are dropped, a run of empty rows becomes one blank line and empty rows at the
 * end of a sheet are dropped, so such a sheet does not turn into thousands of empty lines. The output stops
 * once it exceeds the character budget, so repeated rows with content cannot grow it without bound either;
 * the caller truncates it as it truncates any other extracted text.
 *
 * Annotations (cell comments) are skipped: their paragraphs are not cell content. The XML is read with
 * XMLReader without network access or entity substitution.
 */
final class OdsText {
	private const NS_TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
	private const NS_TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
	private const NS_OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';

	/** Largest number of times one row with content is written; the character budget applies as well. */
	private const MAX_ROW_REPEAT = 1000;
	/** Columns of the largest sheet Calc writes. */
	private const MAX_COLUMNS = 16384;

	/** Text built so far. */
	private string $out = '';
	/** Cells of the current row: list of [text, repeat]. @var list<array{0: string, 1: int}> */
	private array $cells = [];
	/** Text of the current cell. */
	private string $cell = '';
	/** Paragraphs already closed in the current cell. */
	private int $paragraphs = 0;
	/** Empty rows seen since the last row with content in the current sheet. */
	private int $pendingEmptyRows = 0;
	/** Whether the current sheet already wrote a row with content. */
	private bool $sheetHasRows = false;

	/**
	 * @param int $budget characters after which extraction stops
	 */
	private function __construct(
		private int $budget,
	) {
	}

	/**
	 * @param string $xml UTF-8 content.xml of an ODS file
	 * @param int $budget characters after which extraction stops; at least one more than the caller keeps,
	 *                    so the caller still sees that it has to truncate
	 * @return string plain text of all sheets
	 * @throws \RuntimeException when the XML cannot be read
	 */
	public static function fromXml(string $xml, int $budget): string {
		return (new self($budget))->read($xml);
	}

	/**
	 * @param string $xml UTF-8 content.xml
	 * @return string plain text of all sheets
	 * @throws \RuntimeException when the XML cannot be read
	 */
	private function read(string $xml): string {
		$reader = \XMLReader::XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
		if (!$reader instanceof \XMLReader) {
			throw new \RuntimeException('unreadable spreadsheet');
		}
		$previous = libxml_use_internal_errors(true);
		try {
			$this->walk($reader);
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		return rtrim($this->out, "\n") . "\n";
	}

	/**
	 * @throws \RuntimeException when the XML is malformed
	 */
	private function walk(\XMLReader $reader): void {
		$annotationDepth = null;
		$cellRepeat = 1;
		$rowRepeat = 1;
		$inCell = false;
		while (true) {
			$ok = @$reader->read();
			if (!$ok) {
				if (libxml_get_last_error() !== false) {
					throw new \RuntimeException('malformed spreadsheet');
				}
				return;
			}
			if (strlen($this->out) > $this->budget) {
				return;
			}
			$type = $reader->nodeType;
			$ns = $reader->namespaceURI;
			$name = $reader->localName;
			if ($annotationDepth !== null) {
				if ($type === \XMLReader::END_ELEMENT && $reader->depth === $annotationDepth && $ns === self::NS_OFFICE && $name === 'annotation') {
					$annotationDepth = null;
				}
				continue;
			}
			if ($type === \XMLReader::ELEMENT) {
				$empty = $reader->isEmptyElement;
				if ($ns === self::NS_OFFICE && $name === 'annotation') {
					if (!$empty) {
						$annotationDepth = $reader->depth;
					}
				} elseif ($ns === self::NS_TABLE && $name === 'table') {
					$this->startSheet((string)$reader->getAttributeNs('name', self::NS_TABLE));
				} elseif ($ns === self::NS_TABLE && $name === 'table-row') {
					$this->cells = [];
					$rowRepeat = self::repeat($reader->getAttributeNs('number-rows-repeated', self::NS_TABLE));
					if ($empty) {
						$this->endRow($rowRepeat);
					}
				} elseif ($ns === self::NS_TABLE && ($name === 'table-cell' || $name === 'covered-table-cell')) {
					$cellRepeat = self::repeat($reader->getAttributeNs('number-columns-repeated', self::NS_TABLE));
					$this->cell = '';
					$this->paragraphs = 0;
					$inCell = !$empty;
					if ($empty) {
						$this->cells[] = ['', $cellRepeat];
					}
				} elseif ($inCell && $ns === self::NS_TEXT) {
					if ($name === 's') {
						$this->cell .= str_repeat(' ', min(self::repeat($reader->getAttributeNs('c', self::NS_TEXT)), 100));
					} elseif ($name === 'tab' || $name === 'line-break') {
						$this->cell .= ' ';
					} elseif (($name === 'p' || $name === 'h') && $this->paragraphs > 0) {
						$this->cell .= ' ';
					}
				}
			} elseif ($type === \XMLReader::END_ELEMENT) {
				if ($ns === self::NS_TABLE && ($name === 'table-cell' || $name === 'covered-table-cell')) {
					$this->cells[] = [trim($this->cell), $cellRepeat];
					$inCell = false;
				} elseif ($ns === self::NS_TABLE && $name === 'table-row') {
					$this->endRow($rowRepeat);
				} elseif ($inCell && $ns === self::NS_TEXT && ($name === 'p' || $name === 'h')) {
					$this->paragraphs++;
				}
			} elseif ($inCell && ($type === \XMLReader::TEXT || $type === \XMLReader::SIGNIFICANT_WHITESPACE || $type === \XMLReader::WHITESPACE || $type === \XMLReader::CDATA)) {
				$this->cell .= strtr($reader->value, ["\t" => ' ', "\r" => ' ', "\n" => ' ']);
			}
		}
	}

	/**
	 * @param string $name sheet name
	 */
	private function startSheet(string $name): void {
		if ($this->out !== '') {
			$this->out .= "\n";
		}
		$this->out .= '## ' . strtr(trim($name), ["\t" => ' ', "\r" => ' ', "\n" => ' ']) . "\n";
		$this->pendingEmptyRows = 0;
		$this->sheetHasRows = false;
	}

	/**
	 * Writes the collected row $repeat times, or remembers it as empty.
	 *
	 * @param int $repeat value of table:number-rows-repeated
	 */
	private function endRow(int $repeat): void {
		$line = $this->line();
		$this->cells = [];
		if ($line === '') {
			$this->pendingEmptyRows += $repeat;
			return;
		}
		if ($this->pendingEmptyRows > 0 && $this->sheetHasRows) {
			$this->out .= "\n";
		}
		$this->pendingEmptyRows = 0;
		$this->sheetHasRows = true;
		for ($i = min($repeat, self::MAX_ROW_REPEAT); $i > 0 && strlen($this->out) <= $this->budget; $i--) {
			$this->out .= $line . "\n";
		}
	}

	/**
	 * @return string the cells of the current row joined by tabs, without trailing empty cells
	 */
	private function line(): string {
		$cells = $this->cells;
		while ($cells !== [] && $cells[array_key_last($cells)][0] === '') {
			array_pop($cells);
		}
		$line = '';
		$first = true;
		foreach ($cells as [$text, $repeat]) {
			// Interior repeats keep the columns aligned; a sheet has at most 16384 columns.
			for ($i = min($repeat, self::MAX_COLUMNS); $i > 0; $i--) {
				$line .= ($first ? '' : "\t") . $text;
				$first = false;
				if (strlen($line) > $this->budget) {
					return $line;
				}
			}
		}
		return $line;
	}

	/**
	 * @param string|null $value a repeat attribute
	 * @return int the repeat count, at least 1
	 */
	private static function repeat(?string $value): int {
		if ($value === null || !ctype_digit($value)) {
			return 1;
		}
		return max(1, (int)min((float)$value, (float)PHP_INT_MAX));
	}
}
