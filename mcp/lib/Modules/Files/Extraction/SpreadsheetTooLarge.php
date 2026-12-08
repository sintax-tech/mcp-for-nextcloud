<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

/** A spreadsheet that expands past {@see OdsText::MAX_CELLS}: its text is refused whole, never returned in part. */
final class SpreadsheetTooLarge extends \RuntimeException {
	/** @param int $limit the ceiling of expanded cells */
	public function __construct(public readonly int $limit) {
		parent::__construct(ReadingMessages::spreadsheetTooLarge($limit));
	}
}
