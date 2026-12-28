<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCP\Files\File;

/** Keeps the originals the content tools read whole within the administrator's read ceiling of files_read. */
final class OriginalSize {
	/** Static check only. */
	private function __construct() {
	}

	/**
	 * @param File $file the original
	 * @param int $limit {@see \OCA\Mcp\Modules\Files\Extraction\FileReadLimit::maxBytes()}
	 * @return void
	 * @throws ToolFailure when its reported size is over the ceiling, before a byte is read
	 */
	public static function assertWithin(File $file, int $limit): void {
		if ($file->getSize() > $limit) {
			throw new ToolFailure(EditingMessages::originalTooLarge($limit));
		}
	}
}
