<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\XlsxEditingMessages;

/**
 * The `cells` argument of files_office_xlsx_set_cells, checked before the file is read: at most {@see self::MAX_CELLS}
 * plain A1 references, each named once (case ignored), each with a text, number or boolean value, and at most
 * {@see self::MAX_BYTES} of values in total, counted value by value before anything is kept.
 */
final class XlsxCellInput {
	/** Most cells one call writes. */
	public const MAX_CELLS = 200;
	/** Most bytes of values one call writes. */
	public const MAX_BYTES = 1024 * 1024;

	/** Static parsing only. */
	private function __construct() {
	}

	/**
	 * @param mixed $cells the validated map, A1 reference => value
	 * @return list<array{0:XlsxCellRef,1:XlsxCellValue}> the cells in the order given
	 * @throws ToolFailure when a reference, a value, a repetition or the size is refused
	 */
	public static function parse(mixed $cells): array {
		if (!is_array($cells) || $cells === [] || count($cells) > self::MAX_CELLS) {
			throw new ToolFailure(XlsxEditingMessages::tooManyCells(self::MAX_CELLS));
		}
		$out = [];
		$seen = [];
		$bytes = 0;
		foreach ($cells as $key => $raw) {
			$ref = XlsxCellRef::parse((string)$key);
			if ($ref === null) {
				throw new ToolFailure(XlsxEditingMessages::invalidReference());
			}
			if (isset($seen[$ref->a1()])) {
				throw new ToolFailure(XlsxEditingMessages::repeatedCell($ref->a1()));
			}
			$seen[$ref->a1()] = true;
			$value = XlsxCellValue::from($raw);
			if ($value === null) {
				throw new ToolFailure(XlsxEditingMessages::invalidValue($ref->a1(), XlsxCellValue::MAX_TEXT_UNITS));
			}
			$bytes += $value->bytes();
			if ($bytes > self::MAX_BYTES) {
				throw new ToolFailure(XlsxEditingMessages::tooMuchText(self::MAX_BYTES));
			}
			$out[] = [$ref, $value];
		}
		return $out;
	}
}
