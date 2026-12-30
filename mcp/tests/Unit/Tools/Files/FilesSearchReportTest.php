<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\App\IAppManager;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchResult;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What files_search says about itself (#91): which search ran, where, how much it looked at and whether there is more,
 * by name and by content; a content request never answers with names; and nothing an actor may not see is counted.
 */
final class FilesSearchReportTest extends FilesToolsTestCase {
	/** @var list<array<string, mixed>> requests the full-text index received */
	private array $asked = [];

	/** @return void The report of a complete search by name, in its published order. */
	public function testANameSearchReportsWhatItSearched(): void {
		$answer = $this->json('files_search', ['query' => 'ata', 'mode' => 'name']);
		self::assertSame(['search_mode', 'full_text_active', 'searched_on', 'match', 'searched_scope', 'inspected', 'returned', 'truncated', 'next_cursor', 'files'], array_keys($answer));
		self::assertSame(['name', 'substring', ['path' => '/', 'shares_included' => true], 1, 1, false, null],
			[$answer['searched_on'], $answer['match'], $answer['searched_scope'], $answer['inspected'], $answer['returned'], $answer['truncated'], $answer['next_cursor']]);
	}

	/** @return void The automatic mode may use names, and says so in the report and in the notice. */
	public function testAutoSaysThatItFellBackToNames(): void {
		$answer = $this->json('files_search', ['query' => 'ata']);
		self::assertSame(['name', false, SearchMessages::nameOnlyNotice()], [$answer['searched_on'], $answer['full_text_active'], $answer['notice']]);
		self::assertSame(['/Documentos/ata.md'], array_column($answer['files'], 'path'));
	}

	/** @return void A content request without full-text search is an error with the whole report and no name results. */
	public function testAContentRequestWithoutFullTextSearchIsAnError(): void {
		$result = $this->tool('files_search', ['query' => 'ata', 'mode' => 'content', 'path' => '/Documentos']);
		self::assertTrue($result['isError']);
		self::assertArrayNotHasKey('structuredContent', $result);
		self::assertSame(['status' => 'full_text_search_unavailable', 'message' => SearchMessages::contentUnavailable(), 'full_text_active' => false,
			'searched_on' => 'content', 'searched_scope' => ['path' => '/Documentos', 'shares_included' => true], 'inspected' => 0, 'returned' => 0,
			'truncated' => false, 'next_cursor' => null, 'files' => []], json_decode($result['content'][0]['text'], true));
		self::assertSame([], $this->tree->searches, 'no name was searched');
	}

	/** @return void A failing index is told apart from a missing one, and still gives no name results. */
	public function testAContentRequestWhoseIndexFailsIsAnError(): void {
		$this->index(null);
		$result = $this->tool('files_search', ['query' => 'ata', 'mode' => 'content']);
		$answer = json_decode($result['content'][0]['text'], true);
		self::assertTrue($result['isError']);
		self::assertSame(['full_text_search_failed', SearchMessages::contentFailed(), true, []], [$answer['status'], $answer['message'], $answer['full_text_active'], $answer['files']]);
		self::assertStringNotContainsString('cluster', $result['content'][0]['text']);
		self::assertSame([], $this->tree->searches);
	}

	/** @return void A failure after the index answered is not blamed on the index. */
	public function testAContentRequestKeepsAFailureOfTheFilesThemselves(): void {
		$this->index([$this->tree->nodes['/alice/files/Documentos/ata.md']['id']]);
		$this->guard(static fn (): bool => throw new \DomainException('scope'));
		$this->expectException(\DomainException::class);
		$this->tool('files_search', ['query' => 'ata', 'mode' => 'content']);
	}

	/** @return iterable<string, array{array<string, string>, list<string>}> arguments and the paths found */
	public static function nameMatches(): iterable {
		yield 'the name contains it' => [['match' => 'substring'], ['/ata', '/Documentos/ata.md', '/ata 2.md', '/data.md']];
		yield 'the name starts with it' => [['match' => 'prefix'], ['/ata', '/Documentos/ata.md', '/ata 2.md']];
		yield 'it is the whole name' => [['match' => 'exact'], ['/ata']];
		yield 'only inside a folder' => [['path' => 'Documentos/'], ['/Documentos/ata.md']];
		yield 'both' => [['path' => '/Documentos', 'match' => 'exact'], []];
	}

	/** @param array<string, string> $arguments path and match @param list<string> $paths what is found @return void */
	#[DataProvider('nameMatches')]
	public function testPathAndMatchNarrowANameSearch(array $arguments, array $paths): void {
		foreach (['ata' => 5, 'ata 2.md' => 200, 'data.md' => 201] as $name => $id) {
			$this->tree->addFile('/alice/files/' . $name, 'x');
			$this->tree->nodes['/alice/files/' . $name]['id'] = $id;
		}
		$answer = $this->json('files_search', ['query' => 'ATA', 'mode' => 'name'] + $arguments);
		self::assertSame($paths, array_column($answer['files'], 'path'));
		self::assertSame([count($paths), count($paths)], [$answer['inspected'], $answer['returned']]);
		self::assertSame($arguments['match'] ?? 'substring', $answer['match']);
		self::assertSame(isset($arguments['path']) ? '/Documentos' : '/', $answer['searched_scope']['path']);
	}

	/** @return void Every LIKE wildcard of the query stays literal in each match. */
	public function testMatchKeepsWildcardsLiteral(): void {
		foreach (['a_b%', 'axbyy', 'a_b%c'] as $name) {
			$this->tree->addFile('/alice/files/' . $name, 'x');
		}
		self::assertSame(['/a_b%'], array_column($this->json('files_search', ['query' => 'a_b%', 'match' => 'exact'])['files'], 'path'));
		self::assertSame(['/a_b%', '/a_b%c'], array_column($this->json('files_search', ['query' => 'a_b%', 'match' => 'prefix'])['files'], 'path'));
	}

	/** @return void Asking how names match asks for names, also with full-text search active; the content search refuses it. */
	public function testMatchSelectsTheNameSearch(): void {
		$this->index([]);
		$answer = $this->json('files_search', ['query' => 'ata', 'match' => 'prefix']);
		self::assertSame(['name', true, false], [$answer['searched_on'], $answer['full_text_active'], isset($answer['notice'])]);
		self::assertSame([], $this->asked);
		try {
			$this->tool('files_search', ['query' => 'ata', 'mode' => 'content', 'match' => 'prefix']);
			self::fail('The content search took a name match.');
		} catch (ArgumentValidationException $error) {
			self::assertSame(['field' => 'match', 'rule' => SearchMessages::matchNeedsNames()], $error->details());
		}
	}

	/** @return void The path follows the rules of every other tool: a file is no folder, a hidden folder is a missing one. */
	public function testThePathMustBeAVisibleFolder(): void {
		self::assertSame(FilesMessages::notAFolder(), $this->failure('files_search', ['query' => 'ata', 'path' => '/Documentos/ata.md']));
		$this->tree->addFile('/alice/files/Secret/ata.md', 'x');
		$this->guard(static fn (Node $node): bool => !str_contains($node->getPath(), '/Secret'));
		foreach (['/Secret', '/Missing'] as $path) {
			foreach (['name', 'content', 'auto'] as $mode) {
				self::assertSame(CommonMessages::notFound(), $this->failure('files_search', ['query' => 'ata', 'mode' => $mode, 'path' => $path]));
			}
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->tool('files_search', ['query' => 'ata', 'path' => '/../bob']);
	}

	/** @return void Pages by name share nothing, miss nothing and end with a null cursor, past several windows of rows. */
	public function testNamePagesAreDisjointAndComplete(): void {
		$expected = [];
		for ($i = 0; $i < 130; $i++) {
			$this->tree->addFile("/alice/files/page-$i.txt", 'x', 'text/plain', ['readable' => $i % 3 !== 0]);
			if ($i % 3 !== 0) {
				$expected[] = "/page-$i.txt";
			}
		}
		foreach ([7, 40, 86, 100] as $limit) {
			[$found, $pages] = $this->walk(['query' => 'page-', 'match' => 'prefix', 'limit' => $limit]);
			self::assertSame($expected, $found, "limit $limit");
			self::assertCount((int)ceil(count($expected) / $limit), $pages, 'no empty last page');
			foreach ($pages as $page) {
				self::assertSame([false, $page['returned']], [$page['truncated'], $page['inspected']]);
			}
		}
	}

	/** @return void A call stops at its ceiling of rows, says so, and its cursor goes on from there. */
	public function testANameSearchStopsAtItsCeiling(): void {
		for ($i = 0; $i < 520; $i++) {
			$this->tree->addFile("/alice/files/many-$i.txt", 'x', 'text/plain', ['readable' => $i === 510]);
		}
		$first = $this->json('files_search', ['query' => 'many-', 'mode' => 'name']);
		self::assertSame([[], 0, 0, true], [$first['files'], $first['inspected'], $first['returned'], $first['truncated']]);
		self::assertSame(500, array_sum(array_map(static fn ($query): int => $query->getLimit(), $this->tree->searches)));
		$second = $this->json('files_search', ['query' => 'many-', 'mode' => 'name', 'cursor' => $first['next_cursor']]);
		self::assertSame([['/many-510.txt'], false, null], [array_column($second['files'], 'path'), $second['truncated'], $second['next_cursor']]);
	}

	/** @return void Files the actor may not see through MCP change nothing in the report, not even the cursor. */
	public function testHiddenFilesAreNeverCounted(): void {
		$this->tree->addFile('/alice/files/ata-1.md', 'x');
		$shown = $this->json('files_search', ['query' => 'ata', 'mode' => 'name', 'limit' => 2]);
		for ($i = 0; $i < 30; $i++) {
			$this->tree->addFile("/alice/files/Secret/ata-$i.md", 'x');
		}
		$this->guard(static fn (Node $node): bool => !str_contains($node->getPath(), '/Secret'));
		self::assertSame($shown, $this->json('files_search', ['query' => 'ata', 'mode' => 'name', 'limit' => 2]));
		self::assertNull($shown['next_cursor']);

		$ids = array_column(array_filter($this->tree->nodes, static fn (string $path): bool => str_contains($path, 'ata'), ARRAY_FILTER_USE_KEY), 'id');
		$this->index($ids);
		$content = $this->json('files_search', ['query' => 'ata', 'mode' => 'content', 'limit' => 2]);
		self::assertSame([2, 2, false, null], [$content['inspected'], $content['returned'], $content['truncated'], $content['next_cursor']]);
	}

	/** @return void Content pages keep the order of the index, share nothing and miss nothing, also when the index page comes back short. */
	public function testContentPagesAreDisjointAndComplete(): void {
		$ids = $expected = [];
		for ($i = 0; $i < 60; $i++) {
			$ids[] = $this->tree->addFile("/alice/files/doc-$i.txt", 'x', 'text/plain', ['readable' => $i % 4 !== 0]);
			if ($i % 4 !== 0) {
				$expected[] = "/doc-$i.txt";
			}
		}
		$this->index($ids, dropped: [1, 2, 3, 15, 16, 17]);
		$expected = array_values(array_diff($expected, ['/doc-1.txt', '/doc-2.txt', '/doc-3.txt', '/doc-15.txt', '/doc-17.txt']));
		[$found, $pages] = $this->walk(['query' => 'words', 'limit' => 4]);
		self::assertSame($expected, $found);
		self::assertCount((int)ceil(count($expected) / 4), $pages, 'full pages, and no empty last one');
		foreach ($pages as $page) {
			self::assertSame(['content', true, $page['returned'], false], [$page['searched_on'], $page['full_text_active'], $page['inspected'], $page['truncated']]);
			self::assertArrayNotHasKey('match', $page);
		}
		self::assertSame([14], array_values(array_unique(array_column($this->asked, 'size'))));
	}

	/** @return void A folder narrows the content search; the visible documents outside it count as looked at, not as returned. */
	public function testAFolderNarrowsTheContentSearch(): void {
		$inside = $this->tree->nodes['/alice/files/Documentos/ata.md']['id'];
		$this->index([$this->tree->addFile('/alice/files/b.txt', 'x'), $inside, $this->tree->addFile('/alice/files/Documentos2/c.txt', 'x')]);
		$answer = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'path' => '/Documentos']);
		self::assertSame(['/Documentos/ata.md'], array_column($answer['files'], 'path'));
		self::assertSame([3, 1, '/Documentos'], [$answer['inspected'], $answer['returned'], $answer['searched_scope']['path']]);
	}

	/** @return void A file reached by two paths is listed once; a folder lists the path inside it, when that one can be read. */
	public function testAFileWithTwoPathsIsListedOnce(): void {
		$id = $this->tree->addFile('/alice/files/a/ata-two.md', 'x');
		foreach (['b', 'c'] as $folder) {
			$this->tree->addFile("/alice/files/$folder/ata-two.md", 'x', 'text/plain', ['readable' => $folder === 'b']);
			$this->tree->nodes["/alice/files/$folder/ata-two.md"]['id'] = $id;
		}
		$name = $this->json('files_search', ['query' => 'ata-two', 'mode' => 'name']);
		self::assertSame([['/a/ata-two.md'], 1], [array_column($name['files'], 'path'), $name['inspected']]);
		$this->index([$id]);
		foreach (['/' => ['/a/ata-two.md'], '/b' => ['/b/ata-two.md'], '/c' => []] as $path => $found) {
			$content = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'path' => $path]);
			self::assertSame([$found, 1], [array_column($content['files'], 'path'), $content['inspected']], $path);
		}
	}

	/** @return void A content search that finds nothing visible stops at its ceiling and says that it is not the end. */
	public function testAContentSearchStopsAtItsCeiling(): void {
		$this->index(range(100000, 100599));
		$answer = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'limit' => 100]);
		self::assertSame([0, 0, true], [$answer['inspected'], $answer['returned'], $answer['truncated']]);
		self::assertCount(4, $this->asked);
		$last = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'limit' => 100, 'cursor' => $answer['next_cursor']]);
		self::assertSame([false, null], [$last['truncated'], $last['next_cursor']]);
	}

	/** @return void A cursor stays with its own backend, also when full-text search was turned off between two pages. */
	public function testACursorNeverChangesBackend(): void {
		$ids = [];
		foreach (['ata-1.md', 'ata-2.md', 'ata-3.md'] as $name) {
			$ids[] = $this->tree->addFile('/alice/files/' . $name, 'x');
		}
		$this->index($ids);
		$content = $this->json('files_search', ['query' => 'ata', 'limit' => 1])['next_cursor'];
		$name = $this->json('files_search', ['query' => 'ata', 'limit' => 1, 'mode' => 'name'])['next_cursor'];
		self::assertSame('name', $this->json('files_search', ['query' => 'ata', 'cursor' => $name])['searched_on']);
		foreach ([['mode' => 'content', 'cursor' => $name], ['mode' => 'name', 'cursor' => $content], ['mode' => 'auto', 'cursor' => 'x'], ['path' => '/Documentos', 'cursor' => $name]] as $arguments) {
			self::assertSame(SearchMessages::invalidCursor(), $this->failure('files_search', ['query' => 'ata'] + $arguments));
		}
		$this->enabled = ['files_versions'];
		$result = $this->tool('files_search', ['query' => 'ata', 'cursor' => $content]);
		self::assertTrue($result['isError']);
		self::assertSame('full_text_search_unavailable', json_decode($result['content'][0]['text'], true)['status']);
	}

	/**
	 * @param array<string, mixed> $arguments the search
	 * @return array{list<string>, list<array<string, mixed>>} the paths of every page in order, and the pages
	 */
	private function walk(array $arguments): array {
		$found = $pages = [];
		do {
			$pages[] = $page = $this->json('files_search', $arguments);
			array_push($found, ...array_column($page['files'], 'path'));
			$arguments['cursor'] = $page['next_cursor'];
		} while ($page['next_cursor'] !== null && count($pages) < 100);
		return [$found, $pages];
	}

	/**
	 * Turns the full-text search on over a double shaped like the native one: pages by size and number, and documents
	 * dropped from a page after it was cut.
	 *
	 * @param list<int>|null $ids file ids of the index, best match first; null for an index that fails
	 * @param list<int> $dropped positions the Files provider drops
	 * @return void
	 */
	private function index(?array $ids, array $dropped = []): void {
		array_push($this->enabled, 'fulltextsearch', 'files_fulltextsearch');
		$manager = $this->createStub(IFullTextSearchManager::class);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->willReturn(true);
		$manager->method('search')->willReturnCallback(function (array $request, string $userId) use ($ids, $dropped): array {
			self::assertSame(['alice', ['files']], [$userId, $request['providers']]);
			$this->asked[] = $request;
			$page = array_slice($ids ?? throw new \RuntimeException('cluster down'), ($request['page'] - 1) * $request['size'], $request['size'], true);
			$result = $this->createStub(ISearchResult::class);
			$result->method('getDocuments')->willReturn(array_values(array_map(function (int $id): IIndexDocument {
				$document = $this->createStub(IIndexDocument::class);
				$document->method('getId')->willReturn((string)$id);
				$document->method('getExcerpts')->willReturn([]);
				return $document;
			}, array_diff_key($page, array_flip($dropped)))));
			return [$result];
		});
		$this->module = FilesCatalogWiring::replacing($this->module, [IFullTextSearchManager::class => $manager, IAppManager::class => $this->apps]);
	}

	/** @param \Closure(Node): bool $visible what the actor sees through MCP @return void Every read of the module goes through the guard. */
	private function guard(\Closure $visible): void {
		$guard = $this->createStub(FilesAccessGuard::class);
		$guard->method('isVisible')->willReturnCallback($visible);
		$guard->method('filter')->willReturnCallback(static fn (array $nodes): array => array_values(array_filter($nodes, $visible)));
		$guard->method('assertVisible')->willReturnCallback(static function (Node $node) use ($visible): void {
			if (!$visible($node)) {
				throw new NotFoundException();
			}
		});
		$this->module = FilesCatalogWiring::replacing($this->module, [FilesAccessGuard::class => $guard]);
	}
}
