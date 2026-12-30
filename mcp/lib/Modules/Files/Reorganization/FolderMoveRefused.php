<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** A folder kept where it is, always thrown before the storage changed anything. */
final class FolderMoveRefused extends ToolFailure {
	/** One answer for every cause, so it never tells whether something excluded is inside. @return self the refusal */
	public static function unproved(): self {
		return new self(FolderMoveMessages::refused());
	}

	/** The folder itself is hidden now: the answer of a missing one. @return self the refusal */
	public static function hidden(): self {
		return new self(CommonMessages::notFound());
	}
}
