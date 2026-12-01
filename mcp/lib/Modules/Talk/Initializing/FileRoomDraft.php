<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Initializing;

use OCA\Mcp\Modules\Talk\Locating\FileTarget;

/** A file whose conversation Talk may start now, with the name Talk gives its room. */
final class FileRoomDraft {
	/**
	 * @param FileTarget $file the file, every alias admitted through Files
	 * @param string $roomName the name Talk gives the room of the file
	 */
	public function __construct(
		public readonly FileTarget $file,
		public readonly string $roomName,
	) {
	}
}
