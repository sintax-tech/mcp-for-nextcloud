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
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Search\ISearchQuery;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchRequest;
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
		self::assertSame(['search_mode', 'full_text_active', 'searched_on', 'match', 'searched_scope', 'inspected', 'returned', 'truncated', 'more_results', 'pagination', 'next_cursor', 'files'], array_keys($answer));
		self::assertSame(['not_known', 'by_file_id'], [$answer['more_results'], $answer['pagination']]);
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
		self::assertSame(['status' => 'full_text_search_unavailable', 'message' => SearchMessages::contentUnavailable(), 'full_text_active' => false,
			'searched_on' => 'none', 'more_results' => 'none', 'searched_scope' => ['path' => '/Documentos', 'shares_included' => true], 'inspected' => 0, 'returned' => 0,
			'truncated' => false, 'pagination' => 'none', 'next_cursor' => null, 'files' => []], $this->refusal(['query' => 'ata', 'mode' => 'content', 'path' => '/Documentos']));
		self::assertSame([], $this->tree->searches, 'no name was searched');
	}

	/** @return void A failing index is told apart from a missing one, and still gives no name results. */
	public function testAContentRequestWhoseIndexFailsIsAnError(): void {
		$this->index(null);
		$answer = $this->refusal(['query' => 'ata', 'mode' => 'content']);
		self::assertSame(['full_text_search_failed', SearchMessages::contentFailed(), true, 'none', []], [$answer['status'], $answer['message'], $answer['full_text_active'], $answer['searched_on'], $answer['files']]);
		self::assertStringNotContainsString('cluster', json_encode($answer, JSON_THROW_ON_ERROR));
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
		$file = $this->refusal(['query' => 'ata', 'path' => '/Documentos/ata.md']);
		self::assertSame(['folder_unavailable', FilesMessages::notAFolder(), 'none', '/Documentos/ata.md'], [$file['status'], $file['message'], $file['searched_on'], $file['searched_scope']['path']]);
		$this->tree->addFile('/alice/files/Secret/ata.md', 'x');
		$this->guard(static fn (Node $node): bool => !str_contains($node->getPath(), '/Secret'));
		foreach (['name', 'content', 'auto'] as $mode) {
			[$hidden, $missing] = array_map(fn (string $path): array => $this->refusal(['query' => 'ata', 'mode' => $mode, 'path' => $path]), ['/Secret', '/Absent']);
			self::assertSame(['folder_unavailable', CommonMessages::notFound(), 'none'], [$hidden['status'], $hidden['message'], $hidden['searched_on']]);
			self::assertSame(['path' => '/Absent'] + $missing['searched_scope'], $missing['searched_scope']);
			unset($hidden['searched_scope'], $missing['searched_scope']);
			self::assertSame($hidden, $missing);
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
				self::assertSame([false, $page['returned'] + ($page['next_cursor'] === null ? 0 : 1)], [$page['truncated'], $page['inspected']]);
				self::assertSame($page['next_cursor'] === null ? 'not_known' : 'yes', $page['more_results']);
			}
		}
	}

	/** @return void Matches the actor may not read, however many, answer exactly like no match at all: no flag and no cursor tell of them. */
	public function testNamesHiddenPastTheCeilingAnswerLikeNoMatch(): void {
		$none = $this->json('files_search', ['query' => 'many-', 'mode' => 'name']);
		for ($i = 0; $i < 520; $i++) {
			$this->tree->addFile("/alice/files/many-$i.txt", 'x', 'text/plain', ['readable' => false]);
		}
		$this->tree->searches = [];
		self::assertSame($none, $this->json('files_search', ['query' => 'many-', 'mode' => 'name']));
		self::assertSame([[], 0, 0, false, 'not_known', null], [$none['files'], $none['inspected'], $none['returned'], $none['truncated'], $none['more_results'], $none['next_cursor']]);
		self::assertSame(500, array_sum(array_map(static fn ($query): int => $query->getLimit(), $this->tree->searches)));
	}

	/** @return void A window whose rows a storage dropped after the LIMIT, as a Team folder ACL does, is not the end. */
	public function testAnEmptyWindowOfNamesIsNotTheEnd(): void {
		for ($i = 0; $i < 40; $i++) {
			$this->tree->addFile("/alice/files/acl-$i.txt", 'x');
		}
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('isReadable')->willReturn(true);
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/alice/files')));
		$root->method('search')->willReturnCallback(fn (ISearchQuery $query): array => array_values(array_filter($this->tree->rootFolder()->search($query),
			static fn (Node $node): bool => (int)substr($node->getName(), 4) >= 30)));
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$this->module = FilesCatalogWiring::replacing($this->module, [IRootFolder::class => $roots]);
		$first = $this->json('files_search', ['query' => 'acl-', 'mode' => 'name', 'limit' => 4]);
		self::assertSame([[0, 14], [14, 486]], array_map(static fn (ISearchQuery $query): array => [$query->getOffset(), $query->getLimit()], $this->tree->searches), 'the first window holds dropped rows only');
		[$found] = $this->walk(['query' => 'acl-', 'mode' => 'name', 'limit' => 4]);
		self::assertSame(array_map(static fn (int $i): string => "/acl-$i.txt", range(30, 39)), $found);
		self::assertSame(['/acl-30.txt', '/acl-31.txt', '/acl-32.txt', '/acl-33.txt'], array_column($first['files'], 'path'));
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
			self::assertSame(['content', true, $page['returned'], false], [$page['searched_on'], $page['full_text_active'], $page['inspected'] - ($page['next_cursor'] === null ? 0 : 1), $page['truncated']]);
			self::assertArrayNotHasKey('match', $page);
		}
		self::assertSame([50], array_values(array_unique(array_column($this->asked, 'size'))));
	}

	/** @return void A folder narrows the content search; visible documents outside it are neither returned nor counted. */
	public function testAFolderNarrowsTheContentSearch(): void {
		$inside = $this->tree->nodes['/alice/files/Documentos/ata.md']['id'];
		$this->index([$this->tree->addFile('/alice/files/b.txt', 'x'), $inside, $this->tree->addFile('/alice/files/Documentos2/c.txt', 'x')]);
		$answer = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'path' => '/Documentos']);
		self::assertSame(['/Documentos/ata.md'], array_column($answer['files'], 'path'));
		self::assertSame([1, 1, '/Documentos'], [$answer['inspected'], $answer['returned'], $answer['searched_scope']['path']]);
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
			self::assertSame([$found, count($found)], [array_column($content['files'], 'path'), $content['inspected']], $path);
		}
	}

	/** @return void Documents the actor may not reach, however many, answer exactly like no match at all. */
	public function testContentHiddenPastTheCeilingAnswersLikeNoMatch(): void {
		$search = ['query' => 'words', 'mode' => 'content', 'limit' => 100];
		$this->index([]);
		$none = $this->json('files_search', $search);
		self::assertSame([0, 0, false, 'not_known', null], [$none['inspected'], $none['returned'], $none['truncated'], $none['more_results'], $none['next_cursor']]);
		self::assertCount(5, $this->asked);
		$this->index(range(100000, 100599));
		self::assertSame($none, $this->json('files_search', $search));
		self::assertCount(10, $this->asked);
	}

	/** @return void An index page whose documents were all dropped after it was cut is not the end. */
	public function testAnEmptyIndexPageIsNotTheEnd(): void {
		$this->index([...range(100000, 100049), $this->tree->nodes['/alice/files/Documentos/ata.md']['id']], dropped: range(0, 49));
		$answer = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'limit' => 1]);
		self::assertSame(['/Documentos/ata.md'], array_column($answer['files'], 'path'));
	}

	/** @return void Many visible documents outside the folder stop the call with a cursor, and nothing in the folder is lost. */
	public function testAFolderBehindManyOtherDocumentsIsReachedByTheCursor(): void {
		$ids = [];
		for ($i = 0; $i < 270; $i++) {
			$ids[] = $this->tree->addFile("/alice/files/out-$i.txt", 'x');
		}
		$this->index([...$ids, $this->tree->nodes['/alice/files/Documentos/ata.md']['id']]);
		[$found, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'path' => '/Documentos']);
		self::assertSame(['/Documentos/ata.md'], $found);
		self::assertSame([0, 0, true, 'yes'], [$pages[0]['inspected'], $pages[0]['returned'], $pages[0]['truncated'], $pages[0]['more_results']]);
	}

	/** @return void Equal matches that come back in another order, as from another replica, are neither repeated nor lost inside an index page. */
	public function testAnIndexThatChangesItsOrderRepeatsAndLosesNothing(): void {
		$ids = [];
		for ($i = 0; $i < 12; $i++) {
			$ids[] = $this->tree->addFile("/alice/files/tie-$i.txt", 'x');
		}
		$this->index($ids, reversing: true);
		foreach ([1, 5] as $limit) {
			[$found, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'limit' => $limit]);
			self::assertCount(12, $found);
			self::assertCount(12, array_unique($found));
			self::assertSame(['may_repeat_or_omit'], array_values(array_unique(array_column($pages, 'pagination'))));
		}
	}

	/** @return void Only the explicit mode leaves titles out, on every page, and the report says when the provider searched them anyway. */
	public function testOnlyTheExplicitContentSearchLeavesTitlesOut(): void {
		$ids = [$this->tree->addFile('/alice/files/t1.txt', 'x'), $this->tree->addFile('/alice/files/t2.txt', 'x')];
		$this->index($ids);
		[, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'limit' => 1]);
		self::assertSame([false, false], array_column($pages, 'title_included'));
		self::assertSame([['in' => ['content']]], array_values(array_unique(array_map(static fn (array $request): array => $request['options'] ?? [], $this->asked), SORT_REGULAR)));
		$this->asked = [];
		[, $pages] = $this->walk(['query' => 'words', 'limit' => 1]);
		self::assertSame([true, true], array_column($pages, 'title_included'));
		self::assertSame([], array_filter(array_column($this->asked, 'options')));
		// Each kind of content search continues only its own cursor.
		self::assertSame('invalid_cursor', $this->refusal(['query' => 'words', 'mode' => 'content', 'cursor' => $pages[0]['next_cursor']])['status']);
		$this->index($ids, limits: false);
		self::assertTrue($this->json('files_search', ['query' => 'words', 'mode' => 'content'])['title_included']);
	}

	/** @return void Results already found survive an index that fails while the call looks for the next page; the cursor meets the failure. */
	public function testAFailureAfterResultsKeepsThem(): void {
		$this->index([$this->tree->nodes['/alice/files/Documentos/ata.md']['id']], failsFrom: 2);
		$answer = $this->json('files_search', ['query' => 'words']);
		self::assertSame(['content', ['/Documentos/ata.md'], true, 'yes'], [$answer['searched_on'], array_column($answer['files'], 'path'), $answer['truncated'], $answer['more_results']]);
		self::assertSame('full_text_search_failed', $this->refusal(['query' => 'words', 'cursor' => $answer['next_cursor']])['status']);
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
		foreach ([['mode' => 'content', 'cursor' => $name], ['mode' => 'name', 'cursor' => $content], ['match' => 'prefix', 'cursor' => $content], ['mode' => 'auto', 'cursor' => 'x'], ['path' => '/Documentos', 'cursor' => $name]] as $arguments) {
			$refused = $this->refusal(['query' => 'ata'] + $arguments);
			self::assertSame(['invalid_cursor', SearchMessages::invalidCursor(), 'none', $arguments['path'] ?? '/'], [$refused['status'], $refused['message'], $refused['searched_on'], $refused['searched_scope']['path']]);
		}
		$this->enabled = ['files_versions'];
		self::assertSame('full_text_search_unavailable', $this->refusal(['query' => 'ata', 'cursor' => $content])['status']);
	}

	/** @param array<string, mixed> $arguments the search @return array<string, mixed> the report a refused search answers with */
	private function refusal(array $arguments): array {
		return json_decode($this->failure('files_search', $arguments), true, 512, JSON_THROW_ON_ERROR);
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
	 * @param bool $reversing whether every other request answers in the opposite order, as another replica may for equal matches
	 * @param bool $limits whether the provider takes the limit to the content
	 * @param int $failsFrom first index page that fails
	 * @return void
	 */
	private function index(?array $ids, array $dropped = [], bool $reversing = false, bool $limits = true, int $failsFrom = PHP_INT_MAX): void {
		array_push($this->enabled, 'fulltextsearch', 'files_fulltextsearch');
		$manager = $this->createStub(IFullTextSearchManager::class);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->willReturn(true);
		$manager->method('search')->willReturnCallback(function (array $request, string $userId) use ($ids, $dropped, $reversing, $limits, $failsFrom): array {
			self::assertSame(['alice', ['files']], [$userId, $request['providers']]);
			$this->asked[] = $request;
			if ($ids === null || $request['page'] >= $failsFrom) {
				throw new \RuntimeException('cluster down');
			}
			$ids = $reversing && count($this->asked) % 2 === 0 ? array_reverse($ids) : $ids;
			$page = array_slice($ids, ($request['page'] - 1) * $request['size'], $request['size'], true);
			$native = $this->createStub(ISearchRequest::class);
			$native->method('getLimitFields')->willReturn($limits ? $request['options']['in'] ?? [] : []);
			$result = $this->createStub(ISearchResult::class);
			$result->method('getRequest')->willReturn($native);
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
