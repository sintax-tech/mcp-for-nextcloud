<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Images\ImageSearchMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Modules\Files\Reading\FileEntry;
use OCA\Mcp\Modules\Files\Searching\SearchByTagHandler;
use OCA\Mcp\Modules\Files\Searching\TaggedCandidates;
use OCA\Mcp\Modules\Files\Searching\TagSearchCursor;
use OCA\Mcp\Modules\Files\Searching\VisibleTagLookup;
use OCA\Mcp\Modules\Files\Tools\SearchByTag;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOperator;
use OCP\Files\Search\ISearchOrder;
use OCP\Files\Search\ISearchQuery;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * files_search_by_tag over a double of the native search shaped like both pins: one row per pair of a file and a tag
 * with that name (case-insensitive; invisible tags too for an administrator, as QuerySearchHelper joins them), SQL
 * order, LIMIT and OFFSET over rows, and the searched folder dropped only after them (Folder::search). Only files
 * carrying the one resolved visible tag ID, admitted by the Files gate on every alias, are described, each once.
 */
final class SearchByTagTest extends TestCase {
	/** Visible tag "Review". */
	private const REVIEW = '1';
	/** Invisible tag with the same name. */
	private const SHADOW = '2';
	/** Visible tag the administrator selected to hide files from MCP. */
	private const EXCLUSION = '3';
	/** Visible tag whose name differs from "Review" only by case. */
	private const LOWER = '6';
	/** Visible tag with a Unicode name. */
	private const UNICODE = '7';

	/** @var array<string,array{string,bool}> tag ID => name and user visibility */
	private const TAGS = [
		self::REVIEW => ['Review', true],
		self::SHADOW => ['Review', false],
		self::EXCLUSION => ['Hide', true],
		'4' => ['Twin', true],
		'5' => ['Twin', true],
		self::LOWER => ['review', true],
		self::UNICODE => ['Revisão ✓', true],
	];

	/** @var array<int,array{string,list<string>}> file ID => path below the root and its tag IDs */
	private const FILES = [
		10 => ['/only-visible.txt', [self::REVIEW]],
		11 => ['/only-invisible.txt', [self::SHADOW]],
		12 => ['/both.txt', [self::REVIEW, self::SHADOW]],
		13 => ['/Hidden/secret-visible.txt', [self::REVIEW]],
		14 => ['/aliased.txt', [self::REVIEW]],
		15 => ['/Docs', [self::REVIEW]],
		16 => ['/Docs/inner.txt', [self::REVIEW]],
		17 => ['/unreadable.txt', [self::REVIEW]],
		18 => ['/lower.txt', [self::LOWER]],
		19 => ['/twin.txt', ['4']],
	];

	/** Whether the actor is an administrator, for the native search. */
	private bool $admin = false;
	/** Whether the native catalog ignores its visibility filter, as a broken backend would. */
	private bool $ignoresFilter = false;
	/** Whether the native mapper fails. */
	private bool $mapperFails = false;
	/** Whether the exclusion selection can be read. */
	private bool $exclusionsReadable = true;
	/** Whether the visible tag is renamed to "Reviewed" in the catalog. */
	private bool $renamed = false;
	/** @var array<string,bool> visibility overrides by tag ID */
	private array $visibility = [];
	/** @var (\Closure(string): void)|null run on each native search ('search') and after each haveTag ('haveTag') */
	private ?\Closure $during = null;
	/** @var list<array{string,int,int}> every native search: folder path, limit and offset */
	private array $searches = [];
	/** @var list<int> file IDs haveTag was asked about */
	private array $confirmed = [];
	/** @var array<int,array{string,list<string>}> files added by one test, like {@see self::FILES} */
	private array $extraFiles = [];
	/** @var array<string,int> folder path below the root => folder ID */
	private array $folders = ['/Docs' => 15];

	/** @return iterable<string,array{bool}> a user and an administrator */
	public static function callers(): iterable {
		yield 'user' => [false];
		yield 'administrator' => [true];
	}

	/**
	 * Only files carrying the visible tag ID come out, for a user and an administrator alike: a file with only the
	 * invisible homonym, one with a tag that differs by case, an excluded one, an aliased one and an unreadable one stay
	 * out, a file with both tags comes once, and a folder is listed like a file.
	 *
	 * @param bool $admin whether the actor is an administrator
	 * @return void
	 */
	#[DataProvider('callers')]
	public function testOnlyFilesCarryingTheVisibleTagIdAreListed(bool $admin): void {
		$this->admin = $admin;
		$page = $this->page(['tag' => 'Review']);
		self::assertSame(['id' => self::REVIEW, 'name' => 'Review'], $page['tag']);
		self::assertSame(['/only-visible.txt', '/both.txt', '/Docs', '/Docs/inner.txt'], array_column($page['files'], 'path'));
		self::assertSame([false, false, true, false], array_column($page['files'], 'isDir'));
		self::assertSame(['/', 50, null], [$page['folder'], $page['limit'], $page['next_cursor']]);
		$this->assertNoRefusedCandidate($page);
		if ($admin) {
			self::assertContains(11, $this->confirmed, 'the administrator search did return the invisible-only file; haveTag refused it');
		} else {
			self::assertNotContains(11, $this->confirmed, 'a user search never returns the invisible-only file');
		}
	}

	/**
	 * Walking the search one native row per page, the file with both the visible tag and its invisible homonym (two
	 * rows for an administrator) is listed once, and every listed file comes exactly once across pages.
	 *
	 * @param bool $admin whether the actor is an administrator
	 * @return void
	 */
	#[DataProvider('callers')]
	public function testAFileInSeveralRowsIsListedOnceAcrossPages(bool $admin): void {
		$this->admin = $admin;
		[$paths, $pages] = $this->walk(['tag' => 'Review', 'limit' => 1]);
		self::assertSame(['/only-visible.txt', '/both.txt', '/Docs', '/Docs/inner.txt'], $paths);
		self::assertSame($admin ? 11 : 9, $pages, 'one page per native row, and the empty one that ends the search');
	}

	/**
	 * A searched folder that carries the tag itself never shortens a window: its children are all visited with a
	 * window of one, and the end comes only after them.
	 *
	 * @return void
	 */
	public function testATaggedSearchFolderDoesNotEndTheSearchEarly(): void {
		[$paths] = $this->walk(['tag' => 'Review', 'folder' => '/Docs', 'limit' => 1]);
		self::assertSame(['/Docs/inner.txt'], $paths);
		self::assertSame([['/Docs', 1, 0], ['/Docs', 1, 1]], $this->searches);
	}

	/**
	 * A search in a folder with a long ASCII path and a Unicode segment, for a tag with a Unicode name, walks two real
	 * pages through the argument validator: every cursor the server issues it accepts back.
	 *
	 * @return void
	 */
	public function testCursorsOfLongAndUnicodePathsRoundTrip(): void {
		$long = '/' . str_repeat('a', 160) . '/Relatórios — ünïcødé ✓';
		$this->folders[$long] = 30;
		$this->extraFiles = [30 => [$long, []], 31 => [$long . '/primeiro ✓.txt', [self::UNICODE]], 32 => [$long . '/segundo ✓.txt', [self::UNICODE]]];
		[$paths, $pages] = $this->walk(['tag' => 'Revisão ✓', 'folder' => $long, 'limit' => 1]);
		self::assertSame([$long . '/primeiro ✓.txt', $long . '/segundo ✓.txt'], $paths);
		self::assertSame(3, $pages, 'two full pages, then the empty one that ends the search');
	}

	/**
	 * An invisible, unknown, ambiguous, case-different or exclusion tag name gets the same refusal as a missing tag,
	 * with no native search, for a user and an administrator.
	 *
	 * @param bool $admin whether the actor is an administrator
	 * @return void
	 */
	#[DataProvider('callers')]
	public function testOnlyOneVisibleTagWithTheExactNameIsAccepted(bool $admin): void {
		$this->admin = $admin;
		foreach (['Nope', 'Twin', 'Hide', 'REVIEW', 'Revie'] as $name) {
			self::assertSame(ImageSearchMessages::tagNotFound(), $this->refusal(['tag' => $name]), $name);
		}
		$this->visibility[self::REVIEW] = false;
		self::assertSame(ImageSearchMessages::tagNotFound(), $this->refusal(['tag' => 'Review']));
		self::assertSame([], $this->searches);
	}

	/**
	 * An invisible homonym the catalog returns despite its visibility filter still never matches the name.
	 *
	 * @return void
	 */
	public function testAnInvisibleHomonymTheCatalogReturnsAnywayDoesNotMatch(): void {
		$this->ignoresFilter = true;
		$page = $this->page(['tag' => 'Review']);
		self::assertSame(['id' => self::REVIEW, 'name' => 'Review'], $page['tag']);
		$this->assertNoRefusedCandidate($page);
	}

	/** @return iterable<string,array{string,string,bool}> when the tag changes, how, and whether on a page the filter leaves empty */
	public static function tagChanges(): iterable {
		yield 'made invisible during the native search' => ['search', 'invisible', false];
		yield 'made invisible after haveTag' => ['haveTag', 'invisible', false];
		yield 'made invisible during an empty page' => ['search', 'invisible', true];
		yield 'renamed during the native search' => ['search', 'renamed', false];
		yield 'renamed after haveTag' => ['haveTag', 'renamed', false];
	}

	/**
	 * A tag made invisible or renamed while the page is built drops the page with the tag-not-found refusal, also when
	 * the page would have been empty.
	 *
	 * @param string $when 'search' or 'haveTag', the moment the tag changes
	 * @param string $how 'invisible' or 'renamed'
	 * @param bool $empty whether the page is the empty one that ends a search in /Docs
	 * @return void
	 */
	#[DataProvider('tagChanges')]
	public function testATagThatChangesWhileThePageIsBuiltDropsIt(string $when, string $how, bool $empty): void {
		$arguments = ['tag' => 'Review'];
		if ($empty) {
			$arguments += ['folder' => '/Docs', 'limit' => 1];
			$arguments['cursor'] = $this->page($arguments)['next_cursor'];
		}
		$this->during = function (string $moment) use ($when, $how): void {
			if ($moment === $when) {
				$how === 'renamed' ? $this->renamed = true : $this->visibility[self::REVIEW] = false;
			}
		};
		self::assertSame(ImageSearchMessages::tagNotFound(), $this->refusal($arguments));
	}

	/**
	 * A cursor of another folder, or a malformed one, is refused before any native search; a hidden or missing folder
	 * is refused like a missing path, and a file is not a folder.
	 *
	 * @return void
	 */
	public function testCursorsAndFoldersBelongToTheirSearch(): void {
		$cursor = $this->page(['tag' => 'Review', 'limit' => 1])['next_cursor'];
		self::assertIsString($cursor);
		self::assertSame(TaggingMessages::invalidCursor(), $this->refusal(['tag' => 'Review', 'folder' => '/Docs', 'limit' => 1, 'cursor' => $cursor]));
		self::assertSame(TaggingMessages::invalidCursor(), $this->refusal(['tag' => 'Review', 'cursor' => 'not-a-cursor']));
		foreach (['/Hidden', '/Missing'] as $folder) {
			self::assertSame(CommonMessages::notFound(), $this->refusal(['tag' => 'Review', 'folder' => $folder]), $folder);
		}
		self::assertSame(FilesMessages::notAFolder(), $this->refusal(['tag' => 'Review', 'folder' => '/both.txt']));
		self::assertCount(1, $this->searches);
	}

	/**
	 * A failing native mapper or an unreadable exclusion selection fail the whole call, without describing any file.
	 *
	 * @return void
	 */
	public function testBackendFailuresFailTheCall(): void {
		$this->mapperFails = true;
		try {
			$this->page(['tag' => 'Review']);
			self::fail('A failing mapper answered');
		} catch (\RuntimeException $error) {
			self::assertNotInstanceOf(ToolFailure::class, $error);
			self::assertStringNotContainsString('only-visible', $error->getMessage());
		}
		$this->mapperFails = false;
		$this->exclusionsReadable = false;
		$this->expectException(PolicyUnavailable::class);
		$this->page(['tag' => 'Review']);
	}

	/**
	 * The tool is a read under files.read with a required exact tag name, an optional folder, a bounded limit and an
	 * opaque cursor.
	 *
	 * @return void
	 */
	public function testTheDefinitionIsAReadOfTheExistingFilesGrant(): void {
		$definition = SearchByTag::definition();
		self::assertSame(['files_search_by_tag', 'files', 'read', null, false],
			[$definition->name, $definition->module, $definition->operation, $definition->grantAnyOf, $definition->destructiveHint]);
		self::assertSame(['tag'], $definition->inputSchema['required']);
		self::assertSame(['tag', 'folder', 'limit', 'cursor'], array_keys($definition->inputSchema['properties']));
		foreach ([[], ['tag' => ''], ['tag' => 'Review', 'limit' => 101], ['tag' => 'Review', 'cursor' => ''], ['tag' => 'Review', 'offset' => 1]] as $arguments) {
			try {
				ArgumentValidator::validate($definition->inputSchema, $arguments);
				self::fail('Accepted ' . json_encode($arguments));
			} catch (ArgumentValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	/**
	 * @param array<string,mixed> $arguments first-page arguments
	 * @return array{list<string>,int} every listed path across the pages, and the number of pages
	 */
	private function walk(array $arguments): array {
		[$paths, $pages, $cursor] = [[], 0, null];
		do {
			$page = $this->page($arguments + ($cursor === null ? [] : ['cursor' => $cursor]));
			self::assertSame(['tag', 'folder', 'limit', 'next_cursor', 'files'], array_keys($page), 'no count of left-out candidates');
			$paths = [...$paths, ...array_column($page['files'], 'path')];
			[$cursor, $pages] = [$page['next_cursor'], $pages + 1];
			$this->assertNoRefusedCandidate($page);
			self::assertLessThan(50, $pages);
		} while ($cursor !== null);
		return [$paths, $pages];
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments
	 * @return string the message of the refusal they get
	 */
	private function refusal(array $arguments): string {
		try {
			$this->page($arguments);
		} catch (ToolFailure $error) {
			return $error->getMessage();
		}
		self::fail('Not refused: ' . json_encode($arguments));
	}

	/** @param array<string,mixed> $page a decoded page @return void no refused candidate is named in it, and its cursor is sealed */
	private function assertNoRefusedCandidate(array $page): void {
		$text = json_encode($page, JSON_THROW_ON_ERROR);
		foreach (['only-invisible', 'secret-visible', 'aliased', 'unreadable', 'lower', 'Hidden', '"' . self::SHADOW . '"'] as $leak) {
			self::assertStringNotContainsString($leak, $text);
		}
		if ($page['next_cursor'] !== null) {
			self::assertMatchesRegularExpression('/^[0-9a-f]+\|[0-9a-f]{32}\|[0-9a-f]{128}\|3$/', $page['next_cursor'], 'only the native sealed shape');
		}
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments
	 * @return array<string,mixed> the decoded page
	 */
	private function page(array $arguments): array {
		$guard = $this->guard();
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturnCallback(fn (string $uid): Folder => $uid === 'alice' ? $this->folder('') : throw new \OCP\Files\NotPermittedException());
		$access = $this->createMock(NodeAccessInfo::class);
		$access->method('describe')->willReturn(['scope' => NodeAccessInfo::PERSONAL]);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $uid === 'alice' ? $user : null;
		});
		$handler = new SearchByTagHandler(new FilesCallContext($roots, $guard), $guard, new VisibleTagLookup($this->manager(), $guard),
			new TaggedCandidates($users), new TagSearchCursor(new SealingCrypto()), $this->mapper(), new FileEntry($access, new FavoriteSet(new FakeFavorites())));
		$result = (new SearchByTag($handler))->execute(ArgumentValidator::validate(SearchByTag::definition()->inputSchema, $arguments), new ToolContext('alice'));
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return array<int,array{string,list<string>}> every file of the tree, with its tags */
	private function files(): array {
		return self::FILES + $this->extraFiles;
	}

	/**
	 * @param string $id tag ID
	 * @return array{string,bool} its current name and user visibility
	 */
	private function current(string $id): array {
		[$name, $visible] = self::TAGS[$id];
		return [$id === self::REVIEW && $this->renamed ? 'Reviewed' : $name, $this->visibility[$id] ?? $visible];
	}

	/** @return ISystemTagManager the catalog: visibility filter and case-insensitive substring, as getAllTags of both pins */
	private function manager(): ISystemTagManager {
		$manager = $this->createMock(ISystemTagManager::class);
		$manager->method('getAllTags')->willReturnCallback(function ($visible = null, $pattern = null): array {
			$out = [];
			foreach (array_keys(self::TAGS) as $id) {
				[$name, $userVisible] = $this->current((string)$id);
				if (($visible === null || $this->ignoresFilter || $userVisible === (bool)$visible) && ($pattern === null || stripos($name, (string)$pattern) !== false)) {
					$tag = $this->createMock(ISystemTag::class);
					$tag->method('getId')->willReturn((string)$id);
					$tag->method('getName')->willReturn($name);
					$tag->method('isUserVisible')->willReturn($userVisible);
					$out[$id] = $tag;
				}
			}
			return $out;
		});
		foreach (['createTag', 'updateTag', 'deleteTags'] as $write) {
			$manager->expects(self::never())->method($write);
		}
		return $manager;
	}

	/** @return ISystemTagObjectMapper haveTag over the fixed relations, blind to visibility as the native one; nothing else */
	private function mapper(): ISystemTagObjectMapper {
		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->method('haveTag')->willReturnCallback(function (array $ids, string $type, string $tagId): bool {
			if ($this->mapperFails) {
				throw new TagNotFoundException('Tag id(s) not found');
			}
			$this->confirmed[] = (int)$ids[0];
			$have = $type === 'files' && in_array($tagId, $this->files()[(int)$ids[0]][1] ?? [], true);
			if ($this->during !== null) {
				($this->during)('haveTag');
			}
			return $have;
		});
		foreach (['getObjectIdsForTags', 'assignTags', 'unassignTags', 'setObjectIdsForTag'] as $other) {
			$mapper->expects(self::never())->method($other);
		}
		return $mapper;
	}

	/** @return FilesAccessGuard the gate: everything below /Hidden is excluded */
	private function guard(): FilesAccessGuard {
		$hidden = static fn (Node $node): bool => str_contains($node->getPath(), '/Hidden');
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('isVisible')->willReturnCallback(static fn (Node $node): bool => !$hidden($node));
		$guard->method('assertVisible')->willReturnCallback(static function (Node $node) use ($hidden): void {
			if ($hidden($node)) {
				throw new ToolFailure(CommonMessages::notFound());
			}
		});
		$guard->method('getHiddenTagIds')->willReturnCallback(fn (): array => $this->exclusionsReadable ? [self::EXCLUSION] : []);
		$guard->method('isConfigurationValid')->willReturnCallback(fn (): bool => $this->exclusionsReadable);
		return $guard;
	}

	/**
	 * @param string $relative folder path below the root, '' for the root
	 * @return Folder the folder: get, getById and the native search below it
	 */
	private function folder(string $relative): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($relative === '' ? 1 : $this->folders[$relative]);
		$folder->method('getPath')->willReturn('/alice/files' . $relative);
		$folder->method('getName')->willReturn(basename('/' . $relative));
		$folder->method('isReadable')->willReturn(true);
		$folder->method('getRelativePath')->willReturnCallback(static fn (string $path): ?string => str_starts_with($path, '/alice/files/') ? substr($path, 12) : null);
		$folder->method('get')->willReturnCallback(function (string $path) use ($relative): Node {
			foreach ($this->files() as $id => [$filePath]) {
				if ($filePath === $relative . '/' . $path) {
					return $this->node($id);
				}
			}
			return $path === 'Hidden' ? $this->node(99, '/Hidden') : throw new NotFoundException();
		});
		$folder->method('getById')->willReturnCallback(fn (int $id): array => match (true) {
			$id === 14 => [$this->node($id), $this->node($id, '/Hidden/aliased.txt')],
			isset($this->files()[$id]) => [$this->node($id)],
			default => [],
		});
		$folder->method('search')->willReturnCallback(fn (ISearchQuery $query): array => $this->search($relative, $query));
		return $folder;
	}

	/**
	 * The native search of both pins: rows of (file, tag with the name) in the folder and below it, the folder itself
	 * included unless the query leaves it out, invisible tags only for an administrator, ordered by file ID, LIMIT and
	 * OFFSET over rows, then the folder itself dropped.
	 *
	 * @param string $relative searched folder below the root
	 * @param ISearchQuery $query the query the app built
	 * @return list<Node> the nodes of the window
	 */
	private function search(string $relative, ISearchQuery $query): array {
		self::assertSame('alice', $query->getUser()?->getUID());
		self::assertSame([['fileid', ISearchOrder::DIRECTION_ASCENDING]],
			array_map(static fn (ISearchOrder $order): array => [$order->getField(), $order->getDirection()], $query->getOrder()));
		$this->searches[] = [$relative === '' ? '/' : $relative, $query->getLimit(), $query->getOffset()];
		if ($this->during !== null) {
			($this->during)('search');
		}
		$rows = [];
		foreach ($this->files() as $id => [$path, $tags]) {
			if ($path !== $relative && !str_starts_with($path, $relative . '/')) {
				continue;
			}
			foreach ($tags as $tag) {
				// The rows are those the native query joined before any change during this call.
				[$name, $visible] = self::TAGS[$tag];
				if (($visible || $this->admin) && $this->satisfies($query->getSearchOperation(), $id, $name)) {
					$rows[] = $id;
				}
			}
		}
		sort($rows);
		$nodes = array_map(fn (int $id): Node => $this->node($id), array_slice($rows, $query->getOffset(), $query->getLimit()));
		return array_values(array_filter($nodes, static fn (Node $node): bool => $node->getPath() !== '/alice/files' . $relative));
	}

	/**
	 * @param ISearchOperator $operator part of the query
	 * @param int $id file ID of the row
	 * @param string $tagName name of the row's tag
	 * @return bool whether the row satisfies it
	 */
	private function satisfies(ISearchOperator $operator, int $id, string $tagName): bool {
		if ($operator instanceof ISearchBinaryOperator) {
			$values = array_map(fn (ISearchOperator $one): bool => $this->satisfies($one, $id, $tagName), $operator->getArguments());
			return match ($operator->getType()) {
				ISearchBinaryOperator::OPERATOR_AND => !in_array(false, $values, true),
				ISearchBinaryOperator::OPERATOR_OR => in_array(true, $values, true),
				ISearchBinaryOperator::OPERATOR_NOT => !$values[0],
			};
		}
		self::assertInstanceOf(ISearchComparison::class, $operator);
		self::assertSame(ISearchComparison::COMPARE_EQUAL, $operator->getType());
		return match ($operator->getField()) {
			'systemtag' => strcasecmp($tagName, (string)$operator->getValue()) === 0,
			'fileid' => $id === $operator->getValue(),
		};
	}

	/**
	 * @param int $id file ID
	 * @param string|null $path path below the root, the fixed one by default
	 * @return Node a file or, for /Docs and /Hidden, a folder
	 */
	private function node(int $id, ?string $path = null): Node {
		$path ??= $this->files()[$id][0];
		$folderPath = array_search($id, $this->folders, true);
		if ($folderPath !== false) {
			return $this->folder($folderPath);
		}
		$node = $this->createMock($id === 99 ? Folder::class : File::class);
		$node->method('getId')->willReturn($id);
		$node->method('getPath')->willReturn('/alice/files' . $path);
		$node->method('getName')->willReturn(basename($path));
		$node->method('isReadable')->willReturn($id !== 17);
		$node->method('getSize')->willReturn(1);
		$node->method('getMTime')->willReturn(0);
		$node->method('getMimetype')->willReturn('text/plain');
		return $node;
	}
}
