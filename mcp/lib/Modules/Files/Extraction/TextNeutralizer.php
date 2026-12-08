<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

/**
 * Makes document text inert for the reader: bidi embeddings, overrides and isolates (U+202A–202E, U+2066–2069), the
 * directional marks U+200E, U+200F and U+061C, C0 and C1 controls and DEL are removed, so a name like "pago\u{202E}fdp.exe"
 * reads as it is stored. Only the separators the extractors emit survive: tab and line feed; a carriage return or a form
 * feed becomes a line feed. Letters of every script, emoji and ordinary punctuation are kept.
 */
final class TextNeutralizer {
	/** Removed: bidi controls and marks, C0 except tab and line feed, DEL, C1. */
	private const REMOVED = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{0}-\x{8}\x{B}\x{E}-\x{1F}\x{7F}-\x{9F}]+/u';

	/** Static cleaning only. */
	private function __construct() {
	}

	/**
	 * @param string $text valid UTF-8 text of a document
	 * @return string the same text without bidi controls or control characters other than tab and line feed
	 */
	public static function clean(string $text): string {
		$text = str_replace(["\r\n", "\r", "\x0C"], "\n", $text);
		return preg_replace(self::REMOVED, '', $text) ?? $text;
	}
}
