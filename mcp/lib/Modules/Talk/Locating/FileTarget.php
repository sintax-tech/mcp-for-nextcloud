<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Platform\Text\VisibleText;
/** A regular file of the actor's tree whose every alias passed the Files gate, as a file conversation names it. */
final class FileTarget {
	/**
	 * @param int $id native file id, the objectId of its Talk room
	 * @param string $name file name
	 * @param string $path '/'-prefixed path in the actor's own tree
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $path,
	) {
	}

	/**
	 * @return array{fileId:int, name:string, path:string} the file as the tools show it
	 */
	public function toArray(): array {
		return ['fileId' => $this->id, 'name' => VisibleText::markControls($this->name), 'path' => $this->path]
			+ VisibleText::displayPath($this->path);
	}
}
