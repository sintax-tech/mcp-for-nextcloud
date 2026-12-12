<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;

/** Internal browser entries retain the order and identities needed for navigation and selection. */
final class FilesBrowserTest extends FilesToolsTestCase {
	public function testSharedFileNameIsMarkedAndItsEscapedPathStillReopens(): void {
		$hidden = \OCA\Mcp\Tests\Unit\Support\HiddenText::controls();
		$name = 'Report' . $hidden . '.txt';
		$path = '/Documentos/' . $name;
		$this->tree->addFile('/alice/files' . $path, "original\r\n", 'text/plain', ['scope' => 'shared']);
		$raw = $this->tool('files_list', ['path' => '/Documentos'])['content'][0]['text'];
		self::assertDoesNotMatchRegularExpression('/[\p{Cf}\p{Zl}]/u', $raw);
		self::assertStringContainsString('\\udb40\\udc41', $raw);
		$entries = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
		$row = array_values(array_filter($entries, static fn (array $entry): bool => $entry['name'] === 'Report�.txt'))[0];
		self::assertSame($path, '/' . ltrim($row['path'], '/'));
		self::assertSame('/Documentos/Report�.txt', '/' . ltrim($row['displayPath'], '/'));
		self::assertSame("original\r\n", $this->tool('files_read', ['path' => $row['path']])['content'][0]['text']);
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
		self::assertArrayNotHasKey('structuredContent', $legacy);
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
