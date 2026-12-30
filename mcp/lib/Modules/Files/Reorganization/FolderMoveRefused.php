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
	/** Items read before the refusal, which count towards the ceiling of a batch. */
	private int $scanned = 0;

	/** One answer for every cause, so it never tells whether something excluded is inside. @param int $scanned items read before it @return self the refusal */
	public static function unproved(int $scanned = 0): self {
		$refused = new self(FolderMoveMessages::refused());
		$refused->scanned = $scanned;
		return $refused;
	}

	/** Everything inside was proved, but it is not what the person approved. @return self the refusal */
	public static function changed(): self {
		return new self(FolderMoveMessages::changed());
	}

	/** The folder itself is hidden now: the answer of a missing one. @return self the refusal */
	public static function hidden(): self {
		return new self(CommonMessages::notFound());
	}

	/** @return int items read before the refusal */
	public function scanned(): int {
		return $this->scanned;
	}
}
