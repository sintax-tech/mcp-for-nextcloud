<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

/**
 * The text of a search that must stay in the contents.
 *
 * The native request reads "in:filename" out of the text and adds the title to the fields, whatever the caller asked for.
 * It reads no field from a word that begins with a colon, so one before "in:" leaves the word as text to find, and a query
 * cannot widen its own search. Quotes and escapes are not touched: they decide where the native words begin.
 */
final class ContentOnlyQuery {
	/** Every place where a native word can begin with "in:": the start, or after a space, a quote or a null byte, which the native request trims. */
	private const FIELD = '/(?<![^\s"\x00])in:/';

	/** @param string $query query of the caller @return string the same query, whose "in:" words are text */
	public static function text(string $query): string {
		return (string)preg_replace(self::FIELD, ':in:', $query);
	}

	/**
	 * The native request takes the words of its options, such as "meta:" and "is:", out of the text. Without any other word
	 * the index filters by them alone and reads no content; quotes and signs with nothing in them are no word either.
	 *
	 * @param string $search text the native request kept @return bool whether it has something to find in the contents
	 */
	public static function hasText(string $search): bool {
		return preg_match('/[^\s\x00"+-]/', $search) === 1;
	}
}
