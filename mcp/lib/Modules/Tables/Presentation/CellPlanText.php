<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * One stored value in the text of a plan. The chat has it exactly, between quotes and with escapes when it has line
 * breaks, tabs, repeated spaces or hidden characters. The card shows such a value on one line, cuts one above what its
 * line holds, and then sends the answer to the chat.
 */
final class CellPlanText {
	/** Characters of a value shown on the card; not less than the bytes of a card line. */
	private const SHOWN = 1200;

	/** Prevents construction of this static helper. */
	private function __construct() {
	}

	/** @param mixed $value cell value @return string the value, inert */
	public static function value(mixed $value): string {
		if ($value === null || $value === '' || $value === []) {
			return RowWriteMessages::emptyValue();
		}
		$text = is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!PlanText::onCard()) {
			// A value that starts with a quotation mark is quoted too, or it could pass for the quoted form of another one.
			return str_starts_with($text, '"') ? PlanText::quoted($text, preserveShaping: true) : PlanText::identifier($text);
		}
		$length = mb_strlen($text);
		if ($length > self::SHOWN) {
			return PlanText::inexact(RowWriteMessages::longValue(PlanText::inline(mb_substr($text, 0, self::SHOWN), self::SHOWN), $length));
		}
		$shown = PlanText::inline($text, self::SHOWN);
		return PlanText::isPlain($text) ? $shown : PlanText::inexact($shown);
	}

	/** @param array{value:mixed, truncated?:true, totalChars?:int} $cell value as {@see \OCA\Mcp\Modules\Tables\Reading\RowCellText} gives it @return string the value, inert; one cut on reading says it is incomplete and its whole size, in the chat too */
	public static function cell(array $cell): string {
		if (!isset($cell['truncated'])) {
			return self::value($cell['value']);
		}
		$text = is_string($cell['value']) ? $cell['value'] : (string)json_encode($cell['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$start = PlanText::onCard() ? PlanText::inline(mb_substr($text, 0, self::SHOWN), self::SHOWN) : self::value($text);
		return PlanText::inexact(RowWriteMessages::incompleteValue($start, $cell['totalChars']));
	}

	/** @param string $name column name @return string the name in bold and inert; the card marks one it cuts or flattens */
	public static function name(string $name): string {
		if (!PlanText::onCard()) {
			return PlanText::strongIdentifier($name);
		}
		$shown = PlanText::strong($name);
		return PlanText::isPlain($name) && mb_strlen($name) <= PlanText::INLINE_MAX ? $shown : PlanText::inexact($shown);
	}
}
