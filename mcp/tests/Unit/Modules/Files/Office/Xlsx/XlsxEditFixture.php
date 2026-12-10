<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;

/**
 * Real XLSX workbooks for the cell editor, laid out part by part as Excel writes them: a workbook with calcPr, styles,
 * shared strings, worksheets with dimension, cols, merges, protection, and the parts a sheet may point to (tables, pivot
 * tables). Built with ZipArchive through {@see OoxmlFixture}.
 */
final class XlsxEditFixture {
	/** SpreadsheetML namespace declarations of a worksheet. */
	/** Prefix of the SpreadsheetML part content types. */
	public const TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
	public const NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . OoxmlFixture::REL . '"';

	/** Static builders only. */
	private function __construct() {
	}

	/**
	 * @param array<string,array{body:string,rels?:list<array{0:string,1:string,2:string}>,type?:string}> $sheets sheet name =>
	 *        worksheet children (dimension, sheetData, merges...), its relationships and the relationship type
	 * @param list<string> $strings shared strings, plain text
	 * @param array<string,string> $extra more parts (tables, pivot tables, signatures, macros)
	 * @param string $calc the calcPr element of the workbook, '' for none
	 * @return array<string,string> the parts, in archive order
	 */
	public static function parts(array $sheets, array $strings = [], array $extra = [], string $calc = '<calcPr calcId="191029"/>'): array {
		$book = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook ' . self::NS . '><workbookPr/><bookViews><workbookView/></bookViews><sheets>';
		$rels = [['rIdS', 'sharedStrings', 'sharedStrings.xml'], ['rIdT', 'styles', 'styles.xml']];
		$parts = [];
		$i = 0;
		foreach ($sheets as $name => $sheet) {
			$i++;
			$book .= '<sheet name="' . htmlspecialchars($name, ENT_XML1) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
			$rels[] = ['rId' . $i, $sheet['type'] ?? 'worksheet', 'worksheets/sheet' . $i . '.xml'];
			$parts['xl/worksheets/sheet' . $i . '.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet ' . self::NS . '>' . $sheet['body'] . '</worksheet>';
			if (isset($sheet['rels'])) {
				$parts['xl/worksheets/_rels/sheet' . $i . '.xml.rels'] = OoxmlFixture::rels($sheet['rels']);
			}
		}
		$book .= '</sheets><definedNames><definedName name="x">Plan!$A$1</definedName></definedNames>' . $calc . '<extLst/></workbook>';
		$sst = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst ' . self::NS . ' count="' . count($strings) . '" uniqueCount="' . count($strings) . '">';
		foreach ($strings as $text) {
			$sst .= '<si><t>' . htmlspecialchars($text, ENT_XML1) . '</t><phoneticPr fontId="1"/></si>';
		}
		$types = ['xl/workbook.xml' => OfficeDocumentText::XLSX . '.main+xml', 'xl/sharedStrings.xml' => self::TYPE . 'sharedStrings+xml',
			'xl/styles.xml' => self::TYPE . 'styles+xml'];
		$i = 0;
		foreach ($sheets as $sheet) {
			$types['xl/worksheets/sheet' . ++$i . '.xml'] = self::TYPE . ($sheet['type'] ?? 'worksheet') . '+xml';
		}
		foreach (array_keys($extra) as $part) {
			if (str_starts_with($part, 'xl/tables/')) {
				$types[$part] = self::TYPE . 'table+xml';
			}
		}
		return ['[Content_Types].xml' => OoxmlFixture::types($types),
			'_rels/.rels' => OoxmlFixture::rels([['rId1', 'officeDocument', 'xl/workbook.xml']]),
			'xl/workbook.xml' => $book, 'xl/_rels/workbook.xml.rels' => OoxmlFixture::rels($rels),
			'xl/styles.xml' => '<?xml version="1.0"?><styleSheet ' . self::NS . '><cellXfs count="3"><xf/><xf/><xf/></cellXfs></styleSheet>',
			'xl/sharedStrings.xml' => $sst . '</sst>'] + $parts + $extra;
	}

	/**
	 * @param array<string,array{body:string,rels?:list<array{0:string,1:string,2:string}>,type?:string}> $sheets as {@see self::parts()}
	 * @param list<string> $strings shared strings
	 * @param array<string,string> $extra more parts
	 * @return string the workbook bytes
	 */
	public static function xlsx(array $sheets, array $strings = [], array $extra = []): string {
		return OoxmlFixture::zip(self::parts($sheets, $strings, $extra));
	}

	/** @param string $data sheetData children @param string $before children before sheetData @param string $after children after it @return array{body:string} one plain worksheet */
	public static function sheet(string $data, string $before = '<dimension ref="A1:C3"/>', string $after = ''): array {
		return ['body' => $before . '<sheetData>' . $data . '</sheetData>' . $after];
	}

	/** @return array<string,mixed> a plan of files_office_xlsx_set_cells with every key the real one has, for the readability contract */
	public static function samplePlan(): array {
		return ['action' => 'files_office_xlsx_set_cells', 'path' => '/Planilhas/orçamento.xlsx', 'sheet' => 'Plan', 'count' => 2,
			'cells' => [['cell' => 'A1', 'before' => ['kind' => 'text', 'value' => 'Nome', 'length' => 4, 'truncated' => false],
				'after' => ['kind' => 'text', 'value' => str_repeat('Total ', 20), 'length' => 150, 'truncated' => true]],
				['cell' => 'B2', 'before' => ['kind' => 'empty', 'value' => '', 'length' => 0, 'truncated' => false],
				'after' => ['kind' => 'number', 'value' => '12.5', 'length' => 4, 'truncated' => false]]],
			'etag' => 'e1', 'recalculation' => 'Formulas that depend on these cells are recalculated only when the file is next opened.',
			'macros' => 'The workbook contains macros; they are kept unchanged.',
			'access' => ['scope' => 'personal'], 'shared' => [], 'requiresSharedConfirmation' => false,
			'replaces' => ['path' => '/Planilhas/orçamento.xlsx', 'fileId' => 7, 'size' => 4096, 'etag' => 'e1'],
			'backup' => '/MCP backups/Planilhas/orçamento.xlsx', 'recoverable' => true, 'backupNote' => 'A copy is kept.'];
	}
}
