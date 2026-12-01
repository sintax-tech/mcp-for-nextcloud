<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Joining;

use OCA\Mcp\Modules\Talk\Locating\FileTarget;

/** A file whose conversation the actor may join now, with that conversation's native room. */
final class FileJoinDraft {
	/**
	 * @param FileTarget $file the file, every alias admitted through Files
	 * @param object $room the native room of the file, which the actor does not take part in yet
	 */
	public function __construct(
		public readonly FileTarget $file,
		public readonly object $room,
	) {
	}
}
