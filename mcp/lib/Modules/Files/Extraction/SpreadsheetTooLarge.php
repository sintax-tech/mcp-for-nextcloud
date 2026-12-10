<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

/** A spreadsheet that exceeds the cell or byte ceiling: its text is refused whole, never returned in part. */
final class SpreadsheetTooLarge extends \RuntimeException {
	/** Provides the localized refusal for both extraction ceilings. */
	public function __construct() {
		parent::__construct(ReadingMessages::spreadsheetTooLarge());
	}
}
