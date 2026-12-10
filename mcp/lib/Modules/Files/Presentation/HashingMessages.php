<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool description, parameter descriptions and refusals of files_hash. */
final class HashingMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of files_hash */
	public static function hashTool(): string {
		return 'Return the md5 and/or sha256 hash of one file, to identify it across clouds and systems where names and sizes '
			. 'differ. Read-only: the file is never changed. Every hash is computed from the file content by this call '
			. '(source "computed"); one read serves both algorithms. Files above the hash size limit and folders are refused.';
	}

	/** @return string description of the path parameter */
	public static function path(): string {
		return 'Path of the file, relative to the user folder (e.g. /Documents/report.pdf).';
	}

	/** @return string description of the algorithms parameter */
	public static function algorithms(): string {
		return 'Hash algorithms to return: "md5", "sha256" or both (default both).';
	}

	/**
	 * @param int $limit largest size, in bytes, whose hash is calculated
	 * @return string refusal of a file above the hash limit
	 */
	public static function tooLarge(int $limit): string {
		return Translator::t('File exceeds the hash limit of %s bytes; no hash was calculated.', [(string)$limit]);
	}

	/** @return string refusal when the bytes read do not match the size the file had when the read began */
	public static function changedDuringRead(): string {
		return Translator::t('The file changed while its hash was calculated; no hash was returned. Try again.');
	}
}
