<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/**
 * What a cell value becomes in a plan or a receipt: its kind, a preview of at most {@see self::MAX_PREVIEW} characters,
 * its length and whether the preview was cut. The full value is never echoed; a digest of it, kept only inside the edit,
 * lets the receipt compare what was read back with what was written. The output of a call stays small whatever the
 * cells hold.
 */
final class XlsxCellShown {
	/** Most characters of a value shown in a plan or a receipt. */
	public const MAX_PREVIEW = 120;

	/** Static shaping only. */
	private function __construct() {
	}

	/**
	 * @param string $kind the kind of the value (empty, text, number, boolean, error, date)
	 * @param string $text the value as the cell shows it, whole
	 * @return array{kind:string,value:string,length:int,truncated:bool,digest:string} the shown value
	 */
	public static function of(string $kind, string $text): array {
		$length = mb_strlen($text);
		return ['kind' => $kind, 'value' => $length > self::MAX_PREVIEW ? mb_substr($text, 0, self::MAX_PREVIEW) : $text,
			'length' => $length, 'truncated' => $length > self::MAX_PREVIEW, 'digest' => hash('xxh128', $kind . "\0" . $text)];
	}

	/**
	 * @param array{kind:string,value:string,length:int,truncated:bool,digest:string} $shown a shown value
	 * @return array{kind:string,value:string,length:int,truncated:bool} what a plan or a receipt prints of it
	 */
	public static function visible(array $shown): array {
		unset($shown['digest']);
		return $shown;
	}
}
