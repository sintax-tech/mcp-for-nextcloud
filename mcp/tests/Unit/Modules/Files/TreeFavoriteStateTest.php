<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Modules\Files\Reorganization\TreeEntries;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

/**
 * files_tree entries carry the actor's own favorite state like every other Files entry: true, false, or null when
 * Nextcloud cannot tell, after the fields they already had.
 */
final class TreeFavoriteStateTest extends TestCase {
	/**
	 * A favorite is true, another file false, and an unreadable favorites store null, with the existing fields kept.
	 *
	 * @return void
	 */
	public function testTreeEntriesCarryTheThreeFavoriteStates(): void {
		$native = new FakeFavorites();
		$native->favorites = ['alice' => [42], 'bob' => [7]];
		self::assertSame([true, false], [$this->entry($native, 42)['favorite'], $this->entry($native, 7)['favorite']]);
		self::assertSame(['name', 'path', 'isDir', 'size', 'mtime', 'mime', 'access', 'favorite'], array_keys($this->entry($native, 42)));
		$native->failing = ['alice'];
		self::assertNull($this->entry($native, 42)['favorite'], 'unknown is never false');
	}

	/**
	 * @param FakeFavorites $native the native favorites
	 * @param int $id file ID of the entry
	 * @return array<string,mixed> alice's tree entry of that file
	 */
	private function entry(FakeFavorites $native, int $id): array {
		$access = $this->createMock(NodeAccessInfo::class);
		$access->method('describe')->willReturn(['scope' => NodeAccessInfo::PERSONAL]);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn('f.txt');
		$file->method('getMimetype')->willReturn('text/plain');
		return (new TreeEntries($access, new FavoriteSet($native)))->entry($this->createMock(Folder::class), 'alice', $file, '/f.txt');
	}
}
