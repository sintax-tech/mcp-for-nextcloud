<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use RuntimeException;
use ZipArchive;

/** The bytes of the CSV and XLSX files the import proof puts in Files. */
final class SheetFile {
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const RELATIONS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/';

	/** @param list<list<string|int|float|null>> $rows lines, titles first @return string CSV */
	public static function csv(array $rows): string {
		$stream = fopen('php://memory', 'w+b');
		foreach ($rows as $row) {
			fputcsv($stream, $row, ',', '"', '');
		}
		rewind($stream);
		return (string)stream_get_contents($stream);
	}

	/**
	 * @param list<list<string|int|float|null|array{0:string, 1?:string}>> $rows lines, titles first; numbers stay numbers, a list is a formula and the result stored with it
	 * @param list<int> $dates zero-based columns whose numbers are shown as dates
	 * @param array{0?:string, 1?:string} $around XML before and after the cells of the sheet
	 * @param array<string, string> $parts other parts, or others in the place of the ones made here
	 * @return string XLSX with one sheet
	 */
	public static function xlsx(array $rows, array $dates = [], array $around = [], array $parts = []): string {
		$data = '';
		foreach ($rows as $line => $row) {
			$data .= '<row r="' . ($line + 1) . '">';
			foreach ($row as $index => $value) {
				$reference = chr(65 + $index) . ($line + 1);
				if (is_array($value)) {
					$data .= '<c r="' . $reference . '"><f>' . htmlspecialchars($value[0], ENT_XML1) . '</f>' . (isset($value[1]) ? '<v>' . $value[1] . '</v>' : '') . '</c>';
					continue;
				}
				$data .= is_string($value) ? '<c r="' . $reference . '" t="inlineStr"><is><t>' . htmlspecialchars($value, ENT_XML1) . '</t></is></c>'
					: ($value === null ? '' : '<c r="' . $reference . '"' . (in_array($index, $dates, true) ? ' s="1"' : '') . '><v>' . $value . '</v></c>');
			}
			$data .= '</row>';
		}
		$office = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
		return self::zip($parts + [
			'[Content_Types].xml' => '<Types xmlns="' . self::PACKAGE . 'content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
				. '<Override PartName="/xl/workbook.xml" ContentType="' . $office . 'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . $office . 'styles+xml"/>'
				. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="' . $office . 'worksheet+xml"/></Types>',
			'_rels/.rels' => self::relations(['officeDocument' => 'xl/workbook.xml']),
			'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::RELATIONS . '"><sheets><sheet name="Plan" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => self::relations(['worksheet' => 'worksheets/sheet1.xml', 'styles' => 'styles.xml']),
			'xl/styles.xml' => self::styles(),
			'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '">' . ($around[0] ?? '') . '<sheetData>' . $data . '</sheetData>' . ($around[1] ?? '') . '</worksheet>',
		]);
	}

	/** @param int $more formats besides the two in use @return string styles part, whose second format shows a date */
	public static function styles(int $more = 0): string {
		return '<styleSheet xmlns="' . self::MAIN . '"><fonts count="1"><font/></fonts><fills count="1"><fill/></fills><borders count="1"><border/></borders>'
			. '<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="' . (2 + $more) . '"><xf numFmtId="0" xfId="0"/><xf numFmtId="14" xfId="0" applyNumberFormat="1"/>'
			. str_repeat('<xf numFmtId="0" xfId="0"/>', $more) . '</cellXfs></styleSheet>';
	}

	/** @param array<string, string> $targets part by kind of relation @return string relationships part */
	private static function relations(array $targets): string {
		$xml = '';
		$number = 0;
		foreach ($targets as $kind => $target) {
			$xml .= '<Relationship Id="rId' . ++$number . '" Type="' . self::RELATIONS . '/' . $kind . '" Target="' . $target . '"/>';
		}
		return '<Relationships xmlns="' . self::PACKAGE . 'relationships">' . $xml . '</Relationships>';
	}

	/** @param array<string, string> $parts XML by name @return string archive */
	private static function zip(array $parts): string {
		$path = tempnam(sys_get_temp_dir(), 'mcp-it-sheet');
		$zip = new ZipArchive();
		if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException('Cannot build the sheet');
		}
		foreach ($parts as $name => $xml) {
			$zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . $xml);
		}
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}
}
