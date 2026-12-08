<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCP\Files\FileInfo;
use OCP\Files\Search\ISearchOrder;

/**
 * Ordering criterion for file search queries (e.g. mtime desc).
 */
final class SearchOrder implements ISearchOrder {
	public function __construct(
		private string $field,
		private string $direction = self::DIRECTION_DESCENDING,
		private string $extra = '',
	) {}

	/** {@inheritDoc} */
	public function getDirection(): string {
		return $this->direction;
	}

	/** {@inheritDoc} */
	public function getField(): string {
		return $this->field;
	}

	/** {@inheritDoc} */
	public function getExtra(): string {
		return $this->extra;
	}

	/** {@inheritDoc} */
	public function sortFileInfo(FileInfo $a, FileInfo $b): int {
		if ($this->field === 'mtime') {
			$cmp = $a->getMTime() <=> $b->getMTime();
			return $this->direction === self::DIRECTION_DESCENDING ? -$cmp : $cmp;
		}
		if ($this->field === 'name') {
			$cmp = strcasecmp($a->getName(), $b->getName());
			return $this->direction === self::DIRECTION_DESCENDING ? -$cmp : $cmp;
		}
		if ($this->field === 'fileid') {
			// Folder::search merges the rows of several mounts and sorts again with this: keep the SQL order by ID.
			$cmp = (int)$a->getId() <=> (int)$b->getId();
			return $this->direction === self::DIRECTION_DESCENDING ? -$cmp : $cmp;
		}
		return 0;
	}
}
