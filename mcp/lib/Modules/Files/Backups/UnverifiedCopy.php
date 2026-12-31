<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Backups;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;

/** The pre-write copy does not hold the bytes about to be overwritten: nothing was written, and no answer may call it the original. */
final class UnverifiedCopy extends ToolFailure {
	/** The refusal of an edit whose copy failed. */
	public function __construct() {
		parent::__construct(FilesMessages::backupFailed());
	}
}
