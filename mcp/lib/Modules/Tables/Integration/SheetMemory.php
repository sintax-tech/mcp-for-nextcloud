<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;

/**
 * Keeps a sheet within the memory this process really has. PHP ends a process that goes over its limit without a word, and
 * in the middle of an import that would leave rows and no receipt. The library is not asked to stop, it cannot: what it will need is
 * estimated from what the file makes it build, above every file measured with the releases of Tables the import opens with.
 */
final class SheetMemory {
	/** Only one part in so many of the free memory may be used: Tables reads the sheet once more, and other apps listen to each row. */
	private const SHARE = 2;
	/** Bytes the library and the reading of the plan need for a cell, for an XML element or attribute, and for a byte of the file. */
	private const CELL = 1_200;
	private const NODE = 150;
	private const TEXT = 2;

	private int $limit;
	private Closure $used;

	/**
	 * @param int|null $limit bytes the process may use, 0 or less for no limit; null reads memory_limit
	 * @param Closure(): int|null $used bytes in use now; null asks PHP
	 */
	public function __construct(?int $limit = null, ?Closure $used = null) {
		$this->limit = $limit ?? ini_parse_quantity((string)ini_get('memory_limit'));
		$this->used = $used ?? memory_get_usage(...);
	}

	/** @return int bytes a sheet may take now */
	public function free(): int {
		return $this->limit <= 0 ? PHP_INT_MAX : max(0, intdiv($this->limit - ($this->used)(), self::SHARE));
	}

	/**
	 * @param int $cells cells, or what weighs as much as one
	 * @param int $nodes elements and attributes of an XLSX
	 * @param int $bytes bytes of the file, expanded
	 * @param int $fixed bytes needed whatever the file holds
	 * @return void
	 * @throws ToolFailure when the sheet could take more than the free memory allows
	 */
	public function assertRoom(int $cells, int $nodes, int $bytes, int $fixed = 0): void {
		if ($fixed + $cells * self::CELL + $nodes * self::NODE + $bytes * self::TEXT > $this->free()) {
			throw new ToolFailure(ImportRefusals::memory());
		}
	}
}
