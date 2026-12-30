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
use OCP\Files\NotPermittedException;
use OCP\Files\Search\ISearchQuery;
use OCP\Files\StorageNotAvailableException;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchRequest;
use OCP\FullTextSearch\Model\ISearchResult;
use OCP\Lock\LockedException;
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
		self::assertSame([[1], [14, 18, 22]], [array_values(array_unique(array_column($this->asked, 'page'))), array_values(array_diff(array_unique(array_slice(array_column($this->asked, 'size'), 0, 5)), [500]))],
			'no later index page is ever asked for, and each page asks for the listed files and its own');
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
		self::assertSame([110, 500], array_column($this->asked, 'size'));
		$this->index(range(100000, 100599));
		self::assertSame($none, $this->json('files_search', $search));
		self::assertCount(4, $this->asked);
	}

	/** @return void A short answer whose documents were all dropped after it was cut is not the end. */
	public function testAnEmptyIndexAnswerIsNotTheEnd(): void {
		$this->index([...range(100000, 100049), $this->tree->nodes['/alice/files/Documentos/ata.md']['id']], dropped: range(0, 49));
		$answer = $this->json('files_search', ['query' => 'words', 'mode' => 'content', 'limit' => 1]);
		self::assertSame(['/Documentos/ata.md'], array_column($answer['files'], 'path'));
	}

	/** @return void A match behind many visible ones outside the folder is found in the same call; past the ceiling the report tells nothing of what filled the window. */
	public function testAFolderBehindManyOtherDocuments(): void {
		$inside = $this->tree->nodes['/alice/files/Documentos/ata.md']['id'];
		$ids = $this->many(500, 'out');
		$search = ['query' => 'words', 'mode' => 'content', 'path' => '/Documentos'];
		$this->index([...array_slice($ids, 0, 499), $inside]);
		$answer = $this->json('files_search', $search);
		self::assertSame([['/Documentos/ata.md'], 1, false, 'not_known'], [array_column($answer['files'], 'path'), $answer['inspected'], $answer['truncated'], $answer['more_results']]);
		// The same file, and the same answer, with hidden matches in the place of any of the others.
		$this->index([...array_slice($ids, 0, 498), 100000, $inside]);
		self::assertSame($answer, $this->json('files_search', $search));
		$this->index([]);
		$none = $this->json('files_search', $search);
		self::assertSame([[], 0, false, 'not_known', null], [$none['files'], $none['inspected'], $none['truncated'], $none['more_results'], $none['next_cursor']]);
		$hidden = $this->tree->addFile('/alice/files/Documentos/Secret/ata.md', 'x');
		$this->guard(static fn (Node $node): bool => !str_contains($node->getPath(), '/Secret'));
		// Nothing listed: a full window of other files, one with a hidden match in the folder and one of hidden matches only.
		foreach ([[...$ids, $inside], [$hidden, ...$ids], [...array_slice($ids, 0, 499), $hidden], range(100000, 100599)] as $window) {
			$this->index($window);
			self::assertSame($none, $this->json('files_search', $search));
		}
	}

	/** @return iterable<string, array{int, int}> how many equal matches, and the page size */
	public static function ties(): iterable {
		yield 'two matches, one a page' => [2, 1];
		yield '51 matches on two pages' => [51, 50];
		yield '51 matches on many pages' => [51, 7];
		yield '120 matches, the largest page' => [120, 100];
		yield 'as many as the ceiling' => [500, 100];
	}

	/** @param int $count equal matches @param int $limit page size @return void Equal matches that come back in the opposite order, or in any other, are neither repeated nor lost, across index pages too. */
	#[DataProvider('ties')]
	public function testAnIndexThatChangesItsOrderRepeatsAndLosesNothing(int $count, int $limit): void {
		$ids = $this->many($count, 'tie');
		foreach (['reverse', 'shuffle'] as $order) {
			$this->index($ids, order: $order);
			[$found, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'limit' => $limit]);
			self::assertCount($count, $found);
			self::assertCount($count, array_unique($found));
			self::assertCount((int)ceil($count / $limit), $pages);
			self::assertSame(['excludes_listed_files'], array_values(array_unique(array_column($pages, 'pagination'))));
		}
	}

	/** @return void Past the ceiling the last page says that another result was seen and that the search stopped, without a page to ask for. */
	public function testAContentSearchEndsAtItsCeiling(): void {
		$this->index($this->many(510, 'deep'));
		[$found, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'limit' => 100]);
		self::assertCount(500, array_unique($found));
		$last = $pages[4];
		self::assertSame([100, true, 'not_known', null], [$last['returned'], $last['truncated'], $last['more_results'], $last['next_cursor']]);
		self::assertSame([false, 'yes'], [$pages[3]['truncated'], $pages[3]['more_results']]);
		self::assertSame(500, max(array_column($this->asked, 'size')));
		// Another order can bring matches that were past the ceiling before: seen, but with no page left to ask for.
		$this->index($this->many(510, 'other'), order: 'reverse');
		[$found, $pages] = $this->walk(['query' => 'words', 'mode' => 'content', 'limit' => 100]);
		self::assertCount(500, array_unique($found));
		self::assertCount(5, $pages);
		self::assertSame([true, 'yes', null], [$pages[4]['truncated'], $pages[4]['more_results'], $pages[4]['next_cursor']]);
	}

	/** @return iterable<string, array{string, string, string, bool}> mode, query, what was searched and whether titles were */
	public static function fields(): iterable {
		yield 'auto searches both' => ['auto', 'words', 'content', true];
		yield 'auto limited to the content by the query' => ['auto', 'words in:content', 'content', false];
		yield 'auto limited to titles by the query' => ['auto', 'words in:filename', 'title', true];
		yield 'auto with both' => ['auto', 'words in:content in:filename', 'content', true];
		yield 'content' => ['content', 'words', 'content', false];
		yield 'content, never widened by the query' => ['content', 'words in:filename', 'content', false];
		yield 'content, in the first word' => ['content', 'in:filename', 'content', false];
	}

	/** @param string $mode mode @param string $query query @param string $searched expected searched_on @param bool $title expected title_included @return void The report tells the fields the provider really searched, on every page. */
	#[DataProvider('fields')]
	public function testTheReportTellsTheFieldsSearched(string $mode, string $query, string $searched, bool $title): void {
		$this->index($this->many(2, 'field'));
		[$found, $pages] = $this->walk(['query' => $query, 'mode' => $mode, 'limit' => 1]);
		self::assertCount(2, $found);
		self::assertSame([[$searched, $title], [$searched, $title]], array_map(static fn (array $page): array => [$page['searched_on'], $page['title_included']], $pages));
	}

	/** @return iterable<string, array{string, bool}> query and whether it leaves text to find in the contents */
	public static function texts(): iterable {
		yield 'only a tag' => ['meta:review', false];
		yield 'only options' => ['is:local show:all and:x', false];
		yield 'options and empty quotes' => ['meta:review ""', false];
		yield 'options and bare signs' => ['meta:review + -', false];
		yield 'a word and options' => ['budget is:local meta:review', true];
		yield 'a quoted option' => ['"in:filename"', true];
		yield 'a sentence in quotes' => ['"annual budget"', true];
		yield 'an excluded word' => ['-draft', true];
		yield 'another script' => ['預算', true];
	}

	/** @param string $query query @param bool $text whether text is left @return void A search by options alone is never told as a search of the contents; the automatic mode keeps answering it. */
	#[DataProvider('texts')]
	public function testAContentSearchNeedsTextToFind(string $query, bool $text): void {
		$this->index($this->many(1, 'text'));
		self::assertSame(['/text-0.txt'], array_column($this->json('files_search', ['query' => $query])['files'], 'path'));
		if ($text) {
			$answer = $this->json('files_search', ['query' => $query, 'mode' => 'content']);
			self::assertSame(['content', ['/text-0.txt']], [$answer['searched_on'], array_column($answer['files'], 'path')]);
			return;
		}
		$answer = $this->refusal(['query' => $query, 'mode' => 'content']);
		self::assertSame(['full_text_search_failed', 'none', []], [$answer['status'], $answer['searched_on'], $answer['files']]);
	}

	/** @return void The automatic mode sends the query as it always did; each kind of content search continues only its own cursor. */
	public function testTheAutomaticModeKeepsItsRequest(): void {
		$this->index($this->many(2, 'auto'));
		$cursor = $this->json('files_search', ['query' => 'words in:content', 'limit' => 1])['next_cursor'];
		self::assertSame(['words in:content'], array_values(array_unique(array_column($this->asked, 'search'))));
		self::assertSame([], array_filter(array_column($this->asked, 'options')));
		self::assertSame('invalid_cursor', $this->refusal(['query' => 'words in:content', 'mode' => 'content', 'cursor' => $cursor])['status']);
	}

	/** @return void A provider that searches more than the contents gives an explicit content search no result at all. */
	public function testAProviderThatSearchesTitlesAnywayIsRefused(): void {
		$this->index($this->many(2, 'wide'), limits: false);
		$refused = $this->refusal(['query' => 'words', 'mode' => 'content']);
		self::assertSame(['full_text_search_failed', 'none', []], [$refused['status'], $refused['searched_on'], $refused['files']]);
		self::assertCount(2, $this->json('files_search', ['query' => 'words'])['files']);
	}

	/** @return iterable<string, array{string}> the searches that read files */
	public static function backends(): iterable {
		yield 'content' => ['content'];
		yield 'name' => ['name'];
	}

	/** @param string $mode mode @return void A file that goes away while the search runs is left out, like one that is not there. */
	#[DataProvider('backends')]
	public function testAFileThatGoesAwayIsLeftOut(string $mode): void {
		$this->index($this->many(3, 'gone'));
		$this->guard(static fn (Node $node): bool => $node->getName() !== 'gone-0.txt' || throw new NotFoundException('gone-0.txt'));
		$answer = $this->json('files_search', ['query' => 'gone-', 'mode' => $mode]);
		self::assertSame([['/gone-1.txt', '/gone-2.txt'], 2, false, 'not_known', null], [array_column($answer['files'], 'path'), $answer['inspected'], $answer['truncated'], $answer['more_results'], $answer['next_cursor']]);
	}

	/** @return iterable<string, array{string, \Exception, string}> mode, failure of the files and the message of the report */
	public static function fileFailures(): iterable {
		foreach (['content', 'name'] as $mode) {
			yield "$mode: not permitted" => [$mode, new NotPermittedException('secret.txt'), CommonMessages::forbidden()];
			yield "$mode: locked" => [$mode, new LockedException('secret.txt'), CommonMessages::locked()];
			yield "$mode: storage" => [$mode, (new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor(), SearchMessages::filesUnavailable()];
		}
	}

	/** @param string $mode mode @param \Exception $failure failure of the files @param string $message message of the report @return void Files that cannot be read give the report as an error, or what was found with a cursor to the rest; more is never claimed. */
	#[DataProvider('fileFailures')]
	public function testAFailureOfTheFilesCarriesTheReport(string $mode, \Exception $failure, string $message): void {
		$this->index($this->many(3, 'part'));
		$fails = 'part-0.txt';
		$this->guard(static function (Node $node) use (&$fails, $failure): bool {
			return $node->getName() === $fails ? throw $failure : true;
		});
		$refused = $this->refusal(['query' => 'part-', 'mode' => $mode]);
		self::assertSame(['search_failed', $message, 'none', 'none', null, []], [$refused['status'], $refused['message'], $refused['searched_on'], $refused['more_results'], $refused['next_cursor'], $refused['files']]);
		self::assertStringNotContainsString('secret', json_encode($refused, JSON_THROW_ON_ERROR));
		$fails = 'part-2.txt';
		$answer = $this->json('files_search', ['query' => 'part-', 'mode' => $mode]);
		self::assertSame([['/part-0.txt', '/part-1.txt'], true, 'not_known'], [array_column($answer['files'], 'path'), $answer['truncated'], $answer['more_results']]);
		$fails = '';
		$rest = $this->json('files_search', ['query' => 'part-', 'mode' => $mode, 'cursor' => $answer['next_cursor']]);
		self::assertSame([['/part-2.txt'], null], [array_column($rest['files'], 'path'), $rest['next_cursor']]);
	}

	/** @return void A name search that the storage itself refuses answers with the report. */
	public function testAMissingStorageCarriesTheReport(): void {
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('search')->willThrowException(new NotFoundException('secret'));
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$this->module = FilesCatalogWiring::replacing($this->module, [IRootFolder::class => $roots]);
		$refused = $this->refusal(['query' => 'ata', 'mode' => 'name']);
		self::assertSame(['search_failed', CommonMessages::notFound(), 'none'], [$refused['status'], $refused['message'], $refused['searched_on']]);
		// Gone after the first window: what it brought stays.
		$tree = $this->tree->rootFolder();
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/alice/files')));
		$root->method('search')->willReturnCallback(static fn (ISearchQuery $query): array => $query->getOffset() === 0 ? $tree->search($query) : throw new NotFoundException('secret'));
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$this->module = FilesCatalogWiring::replacing($this->module, [IRootFolder::class => $roots]);
		$answer = $this->json('files_search', ['query' => 'ata', 'mode' => 'name']);
		self::assertSame([['/Documentos/ata.md'], true, 'not_known'], [array_column($answer['files'], 'path'), $answer['truncated'], $answer['more_results']]);
		self::assertNotNull($answer['next_cursor']);
	}

	/** @return void A folder whose storage does not answer gives the report in every mode, before any backend is asked, and is not told as a missing one. */
	public function testAFolderOnAnUnavailableStorageCarriesTheReport(): void {
		$this->index([]);
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('get')->willThrowException((new \ReflectionClass(StorageNotAvailableException::class))->newInstanceWithoutConstructor());
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$this->module = FilesCatalogWiring::replacing($this->module, [IRootFolder::class => $roots]);
		foreach (['name', 'content', 'auto'] as $mode) {
			self::assertSame(['status' => 'search_failed', 'message' => SearchMessages::filesUnavailable(), 'full_text_active' => true,
				'searched_on' => 'none', 'more_results' => 'none', 'searched_scope' => ['path' => '/External', 'shares_included' => true], 'inspected' => 0, 'returned' => 0,
				'truncated' => false, 'pagination' => 'none', 'next_cursor' => null, 'files' => []], $this->refusal(['query' => 'ata', 'mode' => $mode, 'path' => '/External']));
		}
		self::assertSame([], $this->asked);
	}

	/** @return void Results already found survive an index that fails while the call looks for the next page; the cursor meets the failure. */
	public function testAFailureAfterResultsKeepsThem(): void {
		$this->index([$this->tree->nodes['/alice/files/Documentos/ata.md']['id']], failsFrom: 2);
		$answer = $this->json('files_search', ['query' => 'words']);
		self::assertSame(['content', ['/Documentos/ata.md'], true, 'not_known'], [$answer['searched_on'], array_column($answer['files'], 'path'), $answer['truncated'], $answer['more_results']]);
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

	/** @param int $count files @param string $name start of their names @return list<int> their IDs, in order */
	private function many(int $count, string $name): array {
		return array_map(fn (int $i): int => $this->tree->addFile("/alice/files/$name-$i.txt", 'x'), range(0, $count - 1));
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
	 * @param string $order "kept", or how every other request changes it, as another replica may for equal matches: "reverse" or "shuffle"
	 * @param bool $limits whether the provider takes the limit to some fields
	 * @param int $failsFrom first request that fails
	 * @return void
	 */
	private function index(?array $ids, array $dropped = [], string $order = 'kept', bool $limits = true, int $failsFrom = PHP_INT_MAX): void {
		$this->enabled = [...array_diff($this->enabled, ['fulltextsearch', 'files_fulltextsearch']), 'fulltextsearch', 'files_fulltextsearch'];
		$before = count($this->asked);
		$manager = $this->createStub(IFullTextSearchManager::class);
		$manager->method('isAvailable')->willReturn(true);
		$manager->method('isProviderIndexed')->willReturn(true);
		$manager->method('search')->willReturnCallback(function (array $request, string $userId) use ($ids, $dropped, $order, $limits, $failsFrom, $before): array {
			self::assertSame(['alice', ['files']], [$userId, $request['providers']]);
			$this->asked[] = $request;
			if ($ids === null || count($this->asked) - $before >= $failsFrom) {
				throw new \RuntimeException('cluster down');
			}
			if ($order !== 'kept' && count($this->asked) % 2 === 0) {
				$ids = $order === 'reverse' ? array_reverse($ids) : (new \Random\Randomizer(new \Random\Engine\Mt19937(count($this->asked))))->shuffleArray($ids);
			}
			$page = array_slice($ids, ($request['page'] - 1) * $request['size'], $request['size'], true);
			$native = $this->createStub(ISearchRequest::class);
			$native->method('getLimitFields')->willReturn($limits ? self::limitFields($request) : []);
			$native->method('getSearch')->willReturn(trim(implode(' ', preg_grep('/^"?(?:in|is|show|meta|and):/', self::words($request), PREG_GREP_INVERT))));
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

	/** @param array<string, mixed> $request request sent to the index @return list<string> the words of its text, split like the native request does */
	private static function words(array $request): array {
		preg_match_all('/[^?]"(?:\\\\.|[^\\\\"])*"|\S+/', ' ' . $request['search'] . ' ', $words);
		return $words[0];
	}

	/** @param array<string, mixed> $request request sent to the index @return list<string> the fields it is limited to, read like the native request and the Files provider do, the text of the query included */
	private static function limitFields(array $request): array {
		$in = $request['options']['in'] ?? [];
		foreach (self::words($request) as $word) {
			if (str_starts_with($word, 'in:')) {
				$in[] = substr($word, 3);
			}
		}
		return [...(in_array('filename', $in, true) ? ['title'] : []), ...(in_array('content', $in, true) ? ['content'] : [])];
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
