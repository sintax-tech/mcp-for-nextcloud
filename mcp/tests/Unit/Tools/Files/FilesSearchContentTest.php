<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Modules\Files\FilesModule;
use OCP\Files\IRootFolder;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchResult;

final class FilesSearchContentTest extends FilesToolsTestCase {
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	public function testFullTextSearchReturnsMetadataAndOnlyDownloadableExcerpts(bool $download): void {
		$this->enabled[] = 'fulltextsearch';
		$this->enabled[] = 'files_fulltextsearch';

		$file = '/alice/files/Documentos/ata.md';
		$this->tree->nodes[$file] = ['scope' => 'shared', 'download' => $download] + $this->tree->nodes[$file];
		$fileId = $this->tree->nodes[$file]['id'];

		$doc = $this->createMock(IIndexDocument::class);
		$doc->method('getId')->willReturn((string)$fileId);
		$doc->expects($download ? self::once() : self::never())->method('getExcerpts')->willReturn([['excerpt' => 'Trecho com <b>destaque</b> do documento']]);

		$searchResult = $this->createMock(ISearchResult::class);
		$searchResult->method('getDocuments')->willReturn([$doc]);

		$ftsManager = $this->createMock(IFullTextSearchManager::class);
		$ftsManager->method('isAvailable')->willReturn(true);
		$ftsManager->method('isProviderIndexed')->with('files')->willReturn(true);
		$ftsManager->method('search')->willReturn([$searchResult]);

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->tree->rootFolder());

		$this->module = $this->buildModuleWithFts($root, $ftsManager);

		$res = $this->json('files_search', ['query' => 'destaque']);
		$this->assertSame('content', $res['search_mode']);
		$this->assertTrue($res['full_text_active']);
		$this->assertArrayNotHasKey('notice', $res);
		$this->assertCount(1, $res['files']);
		$this->assertSame('/Documentos/ata.md', $res['files'][0]['path']);
		if ($download) {
			self::assertSame(['Trecho com destaque do documento'], $res['files'][0]['excerpts']);
		} else {
			self::assertArrayNotHasKey('excerpts', $res['files'][0]);
		}
	}

	public function testFullTextSearchFallbackWhenAppDisabled(): void {
		// fulltextsearch not enabled in $this->enabled
		$ftsManager = $this->createMock(IFullTextSearchManager::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->tree->rootFolder());

		$this->module = $this->buildModuleWithFts($root, $ftsManager);

		$res = $this->json('files_search', ['query' => 'Ata']);
		$this->assertSame('name_only', $res['search_mode']);
		$this->assertFalse($res['full_text_active']);
		$this->assertSame(ReadingMessages::searchNameOnlyNotice(), $res['notice']);
		$this->assertSame(['/Documentos/ata.md'], array_column($res['files'], 'path'));
	}

	public function testFullTextSearchFallbackWhenFtsThrowsException(): void {
		$this->enabled[] = 'fulltextsearch';
		$this->enabled[] = 'files_fulltextsearch';

		$ftsManager = $this->createMock(IFullTextSearchManager::class);
		$ftsManager->method('isAvailable')->willReturn(true);
		$ftsManager->method('isProviderIndexed')->with('files')->willReturn(true);
		$ftsManager->method('search')->willThrowException(new \RuntimeException('FTS cluster unavailable'));

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->tree->rootFolder());

		$this->module = $this->buildModuleWithFts($root, $ftsManager);

		$res = $this->json('files_search', ['query' => 'Ata']);
		$this->assertSame('name_only', $res['search_mode']);
		$this->assertFalse($res['full_text_active']);
		$this->assertSame(ReadingMessages::searchFallbackNotice(), $res['notice']);
		$this->assertSame(['/Documentos/ata.md'], array_column($res['files'], 'path'));
	}

	public function testModeNameForcesNameOnlySearchEvenWhenFtsAvailable(): void {
		$this->enabled[] = 'fulltextsearch';
		$this->enabled[] = 'files_fulltextsearch';

		$ftsManager = $this->createMock(IFullTextSearchManager::class);
		$ftsManager->method('isAvailable')->willReturn(true);
		$ftsManager->method('isProviderIndexed')->with('files')->willReturn(true);
		// search() should not be called when mode is 'name'
		$ftsManager->expects($this->never())->method('search');

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->tree->rootFolder());

		$this->module = $this->buildModuleWithFts($root, $ftsManager);

		$res = $this->json('files_search', ['query' => 'Ata', 'mode' => 'name']);
		$this->assertSame('name_only', $res['search_mode']);
		$this->assertTrue($res['full_text_active']);
		$this->assertArrayNotHasKey('notice', $res);
		$this->assertSame(['/Documentos/ata.md'], array_column($res['files'], 'path'));
	}

	public function testVisibilityGuardFiltersHiddenFileFromFtsAndNameSearch(): void {
		$this->enabled[] = 'fulltextsearch';
		$this->enabled[] = 'files_fulltextsearch';

		$fileId = $this->tree->nodes['/alice/files/Documentos/ata.md']['id'];

		$doc = $this->createMock(IIndexDocument::class);
		$doc->method('getId')->willReturn((string)$fileId);
		$doc->method('getExcerpts')->willReturn(['Trecho do arquivo']);

		$searchResult = $this->createMock(ISearchResult::class);
		$searchResult->method('getDocuments')->willReturn([$doc]);

		$ftsManager = $this->createMock(IFullTextSearchManager::class);
		$ftsManager->method('isAvailable')->willReturn(true);
		$ftsManager->method('isProviderIndexed')->with('files')->willReturn(true);
		$ftsManager->method('search')->willReturn([$searchResult]);

		$guard = $this->createMock(\OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class);
		$guard->method('filter')->willReturn([]); // hides all nodes

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->tree->rootFolder());

		$this->module = $this->buildModuleWithFts($root, $ftsManager, $guard);

		// Content search should filter out the hidden document
		$res = $this->json('files_search', ['query' => 'destaque']);
		$this->assertSame('content', $res['search_mode']);
		$this->assertSame([], $res['files']);

		// Name search should also filter out hidden files
		$resName = $this->json('files_search', ['query' => 'Ata', 'mode' => 'name']);
		$this->assertSame('name_only', $resName['search_mode']);
		$this->assertSame([], $resName['files']);
	}

	private function buildModuleWithFts(
		IRootFolder $root,
		IFullTextSearchManager $ftsManager,
		?\OCA\Mcp\Access\ResourceScope\FilesAccessGuard $guard = null,
	): FilesModule {
		$extractor = new \OCA\Mcp\Modules\Files\Extraction\TextExtractor($this->temp, new \OCA\Mcp\Modules\Files\Extraction\FileReadLimit($this->config->mock($this)));
		$backup = new \OCA\Mcp\Modules\Files\Backups\FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this));
		$access = new \OCA\Mcp\Platform\FileAccess\NodeAccessInfo(\OCA\Mcp\Tests\Unit\Tools\FakeUsers::manager($this, \OCA\Mcp\Tests\Unit\Tools\FakeUsers::DEFAULTS), $this->tree->shareManager());
		$db = $this->createMock(\OCP\IDBConnection::class);
		$db->method('escapeLikeParameter')->willReturnCallback(fn (string $s) => addcslashes($s, '\\_%'));

		$imageTools = FilesImageWiring::build(
			$this->previewManager,
			$access,
			$this->config->mock($this),
			$this->tagManager,
			$this->tagMapper,
			$this->users,
			$this->logger,
			$this->createMock(\Psr\Container\ContainerInterface::class),
			$db,
		);

		return \OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::module(
			$root,
			$extractor,
			$backup,
			$this->users,
			$db,
			$access,
			new \OCA\Mcp\Platform\FileAccess\SharedWriteGuard($access),
			new \OCA\Mcp\Modules\Files\Checkout\CheckoutService(
				$this->createMock(\OCP\IURLGenerator::class),
				$this->config->mock($this),
				$this->time,
				new \OCA\Mcp\OAuth\Storage\TokenHasher($this->config->mock($this)),
				$this->store,
				$this->apps,
				$this->users,
			),
			new \OCA\Mcp\Modules\Files\Integration\VersionTools($this->apps, $this->users, $backup, $access, $this->createMock(\Psr\Container\ContainerInterface::class)),
			\OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::reorganization($access, new \OCA\Mcp\Platform\FileAccess\SharedWriteGuard($access), $this->report(), $this->users),
			new \OCA\Mcp\Modules\Files\Reorganization\MovePlanner((\OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::reorganization($access, new \OCA\Mcp\Platform\FileAccess\SharedWriteGuard($access), $this->report(), $this->users))->copyMoveContext(), $access, new \OCA\Mcp\Platform\FileAccess\SharedWriteGuard($access)),
			$this->batches,
			$this->time,
			$imageTools,
			new \OCA\Mcp\Modules\Files\Images\OcrSupport($this->apps),
			$guard,
			$this->apps,
			$ftsManager,
			fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this),
			writes: $this->tree->unchangedWrite(),
		);
	}
}
