<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Tests\Unit\Tools\Notes\NotesTestModule;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Note bodies stay isolated from their identifying and access metadata. */
final class NoteReadContentTest extends TestCase {
	/** A note retains BOM and CRLF in its sole text block and all published fields in structuredContent. */
	public function testNoteBodyAndMetadataAreSeparate(): void {
		$tree = new FakeTree($this);
		$bytes = "\u{FEFF}# Note\r\nOlá 😀\r\n";
		$id = $tree->addFile('/alice/files/Notes/roundtrip.md', $bytes, 'text/markdown');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn () => $tree->rootFolder());
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $tree->shareManager());
		$module = NotesTestModule::build(new NotesRepository($root, (new InMemoryConfig())->mock($this)),
			$this->createMock(IAppManager::class), $this->createMock(IUserManager::class), new SharedWriteGuard($access), $access, writes: $tree->contentOverwrite());
		$result = $module->call('notes_read', ['id' => $id], 'alice');
		$this->assertSame([['type' => 'text', 'text' => $bytes]], $result['content']);
		$data = $result['structuredContent'];
		foreach (['id', 'title', 'category', 'modified', 'etag', 'path', 'content', 'access'] as $key) {
			$this->assertArrayHasKey($key, $data);
		}
		$this->assertSame($bytes, $data['content']);
		$this->assertTrue($data['lossless']);
		$tree->nodes['/alice/files/Notes/roundtrip.md']['content'] = "Jo\xE3o";
		$result = $module->call('notes_read', ['id' => $id], 'alice');
		$this->assertFalse($result['structuredContent']['lossless']);
		$this->assertSame('invalid_utf8', $result['structuredContent']['lossless_reason']);
	}
}
