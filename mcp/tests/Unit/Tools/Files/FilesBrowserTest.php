<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;

/** The browser only adds a bounded page to legacy directory text and reuses the search and tree reads. */
final class FilesBrowserTest extends FilesToolsTestCase {
	/** @return void A large directory sends only one browser page; paginated calls cover it without gaps. */
	public function testLargeDirectoryPagesTextOnlyWhenRequested(): void {
		$this->tree->addFolder('/alice/files/Projetos');
		$this->tree->addFolder('/alice/files/Projetos/subpasta');
		for ($i = 159; $i >= 0; $i--) {
			$this->tree->addFile(sprintf('/alice/files/Projetos/Proposta & revisão #%03d.txt', $i), 'example');
		}
		$legacy = $this->tool('files_list', ['path' => 'Projetos']);
		$entries = json_decode($legacy['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		$browser = $legacy['structuredContent']['filesBrowser'];
		self::assertCount(161, $entries);
		self::assertSame('subpasta', $entries[0]['name']);
		self::assertArrayNotHasKey('id', $entries[0]);
		self::assertSame('/Projetos', $browser['path']);
		self::assertTrue($browser['hasMore']);
		self::assertSame(25, $browser['nextOffset']);
		self::assertCount(25, $browser['entries']);
		self::assertLessThan(strlen($legacy['content'][0]['text']) / 4, strlen(json_encode($browser, JSON_THROW_ON_ERROR)));
		$seen = [];
		$offset = 0;
		do {
			$result = $this->tool('files_list', ['path' => '/Projetos', 'limit' => FilesBrowserResult::PAGE_SIZE, 'offset' => $offset]);
			$page = $result['structuredContent']['filesBrowser'];
			$text = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame(array_column($text, 'path'), array_column($page['entries'], 'path'));
			self::assertSame($offset, $page['offset']);
			self::assertLessThan(24 * 1024, strlen(json_encode($result, JSON_THROW_ON_ERROR)));
			if ($offset === 0) self::assertSame($browser, $page);
			array_push($seen, ...array_column($page['entries'], 'path'));
			$offset = $page['nextOffset'];
			self::assertSame($offset !== null, $page['hasMore']);
		} while ($offset !== null && count($seen) < 200);
		self::assertNull($offset);
		self::assertSame(array_column($entries, 'path'), $seen);
		self::assertEmpty($this->tree->ops);
	}

	/** @return void Selected roots with the same name page by ID, while legacy text preserves storage order. */
	public function testEqualNamesPageByIdWithoutChangingLegacyTextOrder(): void {
		$first = (string)$this->tree->addFolder('/alice/files/Área A/Contratos');
		$second = (string)$this->tree->addFolder('/alice/files/Área B/Contratos');
		$root = $this->tree->rootFolder();
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('scopeRoots')->willReturn([$root->get('Área B/Contratos'), $root->get('Área A/Contratos')]);
		$guard->method('filter')->willReturnArgument(0);
		$this->module = FilesCatalogWiring::replacing($this->module, [FilesAccessGuard::class => $guard]);

		$legacy = $this->tool('files_list', ['path' => '/', 'offset' => 1]);
		$fullText = json_decode($legacy['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['/Área B/Contratos', '/Área A/Contratos'], array_column($fullText, 'path'));
		self::assertSame([$first, $second], array_column($legacy['structuredContent']['filesBrowser']['entries'], 'id'));
		$firstPage = $this->tool('files_list', ['path' => '/', 'limit' => 1]);
		self::assertSame([$first], array_column($firstPage['structuredContent']['filesBrowser']['entries'], 'id'));
		$secondPage = $this->tool('files_list', ['path' => '/', 'limit' => 1, 'offset' => 1]);
		self::assertSame([$second], array_column($secondPage['structuredContent']['filesBrowser']['entries'], 'id'));
		self::assertNull($secondPage['structuredContent']['filesBrowser']['nextOffset']);
	}

	/** @return void Search and tree send the same ordered results with the IDs needed to select a file. */
	public function testSearchAndTreeReuseAdmittedTextEntries(): void {
		$path = '/Documentos/Proposta & revisão #01.txt';
		$id = (string)$this->tree->addFile('/alice/files' . $path, 'Text for the preview.');
		$search = $this->tool('files_search', ['query' => 'revisão', 'mode' => 'name', 'limit' => 1]);
		$searchText = json_decode($search['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($path, $searchText['files'][0]['path']);
		self::assertArrayNotHasKey('id', $searchText['files'][0]);
		$expected = $search['structuredContent']['filesBrowser']['entries'];
		self::assertSame([$id], array_column($expected, 'id'));
		$tree = $this->tool('files_tree', ['path' => '/Documentos', 'depth' => 1, 'limit' => 1]);
		$treeText = json_decode($tree['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($path, $treeText['entries'][0]['path']);
		self::assertArrayNotHasKey('id', $treeText['entries'][0]);
		self::assertTrue($treeText['truncated']);
		$treeBrowser = $tree['structuredContent']['filesBrowser'];
		self::assertTrue($treeBrowser['truncated']);
		self::assertSame($expected, $treeBrowser['entries']);
		self::assertSame('Text for the preview.', $this->tool('files_read', ['path' => $path])['content'][0]['text']);
		self::assertEmpty($this->tree->ops);
	}
}
