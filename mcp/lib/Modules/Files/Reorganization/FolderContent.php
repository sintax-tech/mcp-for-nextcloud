<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

/** What a complete check of a folder found: only visible items, by file id. */
final class FolderContent {
	/** @param list<int> $ids file id of every item inside, at any depth */
	public function __construct(public readonly array $ids) {
	}

	/** @return int items inside, at any depth */
	public function items(): int {
		return count($this->ids);
	}

	/** @return 'empty'|'clean' whether the folder has nothing inside, or only items that are not excluded */
	public function state(): string {
		return $this->ids === [] ? 'empty' : 'clean';
	}
}
