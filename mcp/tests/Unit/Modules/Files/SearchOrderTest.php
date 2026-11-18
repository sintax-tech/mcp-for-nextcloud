<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Searching\SearchOrder;
use OCP\Files\FileInfo;
use OCP\Files\Search\ISearchOrder;
use PHPUnit\Framework\TestCase;

/**
 * Folder::search of both pins concatenates the rows of each mount and sorts them again with ISearchOrder::sortFileInfo;
 * an order by file ID must restore the SQL order across the mounts, or the tag search pages would skip or repeat files.
 */
final class SearchOrderTest extends TestCase {
	/**
	 * Rows of two mounts, each already ordered by the query, come back in one global order by file ID, both ways.
	 *
	 * @return void
	 */
	public function testFileIdOrderInterleavesTheRowsOfSeveralMounts(): void {
		$home = [$this->info(3), $this->info(8), $this->info(12)];
		$share = [$this->info(5), $this->info(9), $this->info(9)];
		$merged = array_merge($home, $share);
		usort($merged, [new SearchOrder('fileid', ISearchOrder::DIRECTION_ASCENDING), 'sortFileInfo']);
		self::assertSame([3, 5, 8, 9, 9, 12], array_map(static fn (FileInfo $info): int => (int)$info->getId(), $merged));
		usort($merged, [new SearchOrder('fileid', ISearchOrder::DIRECTION_DESCENDING), 'sortFileInfo']);
		self::assertSame([12, 9, 9, 8, 5, 3], array_map(static fn (FileInfo $info): int => (int)$info->getId(), $merged));
	}

	/**
	 * An order the class does not know keeps the given order, as before.
	 *
	 * @return void
	 */
	public function testAnUnknownFieldKeepsTheGivenOrder(): void {
		$rows = [$this->info(8), $this->info(3)];
		usort($rows, [new SearchOrder('size', ISearchOrder::DIRECTION_ASCENDING), 'sortFileInfo']);
		self::assertSame([8, 3], array_map(static fn (FileInfo $info): int => (int)$info->getId(), $rows));
	}

	/** @param int $id file ID @return FileInfo a row of the search */
	private function info(int $id): FileInfo {
		$info = $this->createMock(FileInfo::class);
		$info->method('getId')->willReturn($id);
		return $info;
	}
}
