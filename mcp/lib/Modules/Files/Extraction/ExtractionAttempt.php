<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\Text\ExtractedText;

/** Preserves resource parser fallback while allowing tools to separate a failed extraction notice. */
final class ExtractionAttempt {
	/**
	 * @param string $name original file name for a client-safe notice
	 * @param callable():string $extract document parser
	 * @param bool $throwOnFailure whether the caller formats parser failure metadata itself
	 * @return string normalized extracted text or a notice for resource callers
	 * @throws \Throwable when propagation is requested and parsing fails
	 */
	public static function run(string $name, callable $extract, bool $throwOnFailure): string {
		try {
			return trim(ExtractedText::utf8($extract(), preserveControls: true), " \t\n");
		} catch (\Throwable $error) {
			if ($throwOnFailure) {
				throw $error;
			}
			// A spreadsheet past an extraction ceiling says so, instead of looking corrupt.
			return OfficeRefusals::notice($error) ?? ($error instanceof SpreadsheetTooLarge ? $error->getMessage() : ReadingMessages::notExtracted($name));
		}
	}
}
