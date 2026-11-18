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
use OCA\Mcp\Modules\Files\Reading\FileEntry;
use OCA\Mcp\Modules\Files\Searching\SearchByTagHandler;
use OCA\Mcp\Modules\Files\Searching\VisibleTagLookup;
use OCA\Mcp\Modules\Files\Tools\SearchByTag;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * files_search_by_tag over doubles of the native search that behave as both pins do (Folder::searchBySystemTag matches
 * the tag name case-insensitively, invisible tags too for an administrator): only files that carry the one resolved
 * visible tag ID, and that the Files gate admits on every alias, are described; nothing about a refused candidate leaks.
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

	/** @var array<string,array{string,bool}> tag ID => name and user visibility */
	private const TAGS = [
		self::REVIEW => ['Review', true],
		self::SHADOW => ['Review', false],
		self::EXCLUSION => ['Hide', true],
		'4' => ['Twin', true],
		'5' => ['Twin', true],
		self::LOWER => ['review', true],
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
	/** @var list<array{string,int,int}> every native search: folder path, limit and offset */
	private array $searches = [];
	/** @var list<int> file IDs haveTag was asked about */
	private array $confirmed = [];

	/** @return iterable<string,array{bool}> a user and an administrator */
	public static function callers(): iterable {
		yield 'user' => [false];
		yield 'administrator' => [true];
	}

	/**
	 * Only files carrying the visible tag ID come out, for a user and an administrator alike: a file with only the
	 * invisible homonym, one with a tag that differs by case, an excluded one, an aliased one and an unreadable one stay
	 * out, and a folder is listed like a file.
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
		self::assertSame(['/', 0, 50, null], [$page['folder'], $page['offset'], $page['limit'], $page['next_offset']]);
		$this->assertNoRefusedCandidate($page);
		if ($admin) {
			self::assertContains(11, $this->confirmed, 'the administrator search did return the invisible-only file; haveTag refused it');
		} else {
			self::assertNotContains(11, $this->confirmed, 'a user search never returns the invisible-only file');
		}
	}

	/**
	 * An invisible, unknown, ambiguous or exclusion tag name gets the same refusal as a missing tag, with no native
	 * search, for a user and an administrator.
	 *
	 * @param bool $admin whether the actor is an administrator
	 * @return void
	 */
	#[DataProvider('callers')]
	public function testOnlyOneVisibleTagWithTheExactNameIsAccepted(bool $admin): void {
		$this->admin = $admin;
		foreach (['Nope', 'Twin', 'Hide', 'REVIEW', 'Revie'] as $name) {
			try {
				$this->page(['tag' => $name]);
				self::fail('Accepted ' . $name);
			} catch (ToolFailure $error) {
				self::assertSame([ToolFailure::class, ImageSearchMessages::tagNotFound()], [$error::class, $error->getMessage()], $name);
			}
		}
		self::assertSame([], $this->searches);
		$this->setTagsVisibility(self::REVIEW, false);
		try {
			$this->page(['tag' => 'Review']);
			self::fail('An invisible-only name was accepted');
		} catch (ToolFailure $error) {
			self::assertSame(ImageSearchMessages::tagNotFound(), $error->getMessage());
		}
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

	/**
	 * The page is the native one: next_offset follows the native search, a page the post-filter emptied is still a
	 * continuation, and nothing says how many candidates were left out or loops to fill the page.
	 *
	 * @return void
	 */
	public function testPagesFollowTheNativeSearchWithoutCountsOrLoops(): void {
		$this->admin = true;
		$first = $this->page(['tag' => 'Review', 'limit' => 2]);
		self::assertSame([['/only-visible.txt'], 2], [array_column($first['files'], 'path'), $first['next_offset']]);
		$second = $this->page(['tag' => 'Review', 'limit' => 2, 'offset' => 2]);
		self::assertSame([['/both.txt'], 4], [array_column($second['files'], 'path'), $second['next_offset']]);
		// Candidates 13 (excluded) and 14 (excluded alias): the post-filter empties the page, which still continues.
		$emptied = $this->page(['tag' => 'Review', 'limit' => 2, 'offset' => 3]);
		self::assertSame([[], 5], [$emptied['files'], $emptied['next_offset']], 'an emptied page still continues');
		// Candidate 18 only carries the visible "review": the last native page, emptied too, ends the search.
		$last = $this->page(['tag' => 'Review', 'limit' => 2, 'offset' => 8]);
		self::assertSame([[], null], [$last['files'], $last['next_offset']]);
		foreach ([$first, $second, $emptied, $last] as $page) {
			self::assertSame(['tag', 'folder', 'offset', 'limit', 'next_offset', 'files'], array_keys($page), 'no count of left-out candidates');
		}
		self::assertSame([['/', 2, 0], ['/', 2, 2], ['/', 2, 3], ['/', 2, 8]], $this->searches, 'one native search per call');
	}

	/**
	 * The folder narrows the native search; a hidden or missing folder is refused like a missing path and a file is not
	 * a folder.
	 *
	 * @return void
	 */
	public function testTheFolderNarrowsTheSearchAndAHiddenOneIsRefusedLikeAMissingOne(): void {
		$page = $this->page(['tag' => 'Review', 'folder' => '/Docs']);
		self::assertSame(['/Docs/inner.txt'], array_column($page['files'], 'path'));
		self::assertSame([['/Docs', 50, 0]], $this->searches);
		foreach (['/Hidden', '/Missing'] as $folder) {
			try {
				$this->page(['tag' => 'Review', 'folder' => $folder]);
				self::fail('Searched ' . $folder);
			} catch (ToolFailure $error) {
				self::assertSame(CommonMessages::notFound(), $error->getMessage(), $folder);
			}
		}
		try {
			$this->page(['tag' => 'Review', 'folder' => '/both.txt']);
			self::fail('Searched a file');
		} catch (ToolFailure $error) {
			self::assertSame(FilesMessages::notAFolder(), $error->getMessage());
		}
		self::assertCount(1, $this->searches);
	}

	/**
	 * A failing native mapper, an unreadable exclusion selection or a failing catalog fail the whole call, without
	 * describing any file.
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
	 * The tool is a read under files.read with a required exact tag name, an optional folder and bounded paging.
	 *
	 * @return void
	 */
	public function testTheDefinitionIsAReadOfTheExistingFilesGrant(): void {
		$definition = SearchByTag::definition();
		self::assertSame(['files_search_by_tag', 'files', 'read', null, false],
			[$definition->name, $definition->module, $definition->operation, $definition->grantAnyOf, $definition->destructiveHint]);
		self::assertSame(['tag'], $definition->inputSchema['required']);
		self::assertSame(['tag', 'folder', 'limit', 'offset'], array_keys($definition->inputSchema['properties']));
		foreach ([[], ['tag' => ''], ['tag' => 'Review', 'limit' => 101], ['tag' => 'Review', 'offset' => -1], ['tag' => 'Review', 'tag_id' => '1']] as $arguments) {
			try {
				ArgumentValidator::validate($definition->inputSchema, $arguments);
				self::fail('Accepted ' . json_encode($arguments));
			} catch (ArgumentValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	/** @param array<string,mixed> $page a decoded page @return void no refused candidate is named in it */
	private function assertNoRefusedCandidate(array $page): void {
		$text = json_encode($page, JSON_THROW_ON_ERROR);
		foreach (['only-invisible', 'secret-visible', 'aliased', 'unreadable', 'lower', 'Hidden', '"' . self::SHADOW . '"'] as $leak) {
			self::assertStringNotContainsString($leak, $text);
		}
	}

	/**
	 * @param string $id tag ID
	 * @param bool $visible new user visibility
	 * @return void the tag table changed for the next call
	 */
	private function setTagsVisibility(string $id, bool $visible): void {
		$this->visibility[$id] = $visible;
	}

	/** @var array<string,bool> visibility overrides by tag ID */
	private array $visibility = [];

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
		$handler = new SearchByTagHandler(new FilesCallContext($roots, $guard), $guard, new VisibleTagLookup($this->manager(), $guard),
			$this->mapper(), new FileEntry($access));
		$result = (new SearchByTag($handler))->execute(ArgumentValidator::validate(SearchByTag::definition()->inputSchema, $arguments), new ToolContext('alice'));
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return ISystemTagManager the catalog: visibility filter and case-insensitive substring, as getAllTags of both pins */
	private function manager(): ISystemTagManager {
		$manager = $this->createMock(ISystemTagManager::class);
		$manager->method('getAllTags')->willReturnCallback(function ($visible = null, $pattern = null): array {
			$out = [];
			foreach (self::TAGS as $id => [$name, $userVisible]) {
				$userVisible = $this->visibility[$id] ?? $userVisible;
				if (($visible === null || $this->ignoresFilter || $userVisible === (bool)$visible) && ($pattern === null || stripos($name, (string)$pattern) !== false)) {
					$out[$id] = $this->tag((string)$id, $name, $userVisible);
				}
			}
			return $out;
		});
		foreach (['createTag', 'updateTag', 'deleteTags'] as $write) {
			$manager->expects(self::never())->method($write);
		}
		return $manager;
	}

	/**
	 * @param string $id tag ID
	 * @param string $name tag name
	 * @param bool $visible user visibility
	 * @return ISystemTag the tag
	 */
	private function tag(string $id, string $name, bool $visible): ISystemTag {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn($id);
		$tag->method('getName')->willReturn($name);
		$tag->method('isUserVisible')->willReturn($visible);
		return $tag;
	}

	/** @return ISystemTagObjectMapper haveTag over the fixed relations; nothing else may be called */
	private function mapper(): ISystemTagObjectMapper {
		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->method('haveTag')->willReturnCallback(function (array $ids, string $type, string $tagId): bool {
			if ($this->mapperFails) {
				throw new TagNotFoundException('Tag id(s) not found');
			}
			$this->confirmed[] = (int)$ids[0];
			return $type === 'files' && in_array($tagId, self::FILES[(int)$ids[0]][1] ?? [], true);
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
	 * @return Folder the folder: get, getById and the native search by tag below it
	 */
	private function folder(string $relative): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($relative === '' ? 1 : 15);
		$folder->method('getPath')->willReturn('/alice/files' . $relative);
		$folder->method('getName')->willReturn(basename('/' . $relative));
		$folder->method('isReadable')->willReturn(true);
		$folder->method('getRelativePath')->willReturnCallback(static fn (string $path): ?string => str_starts_with($path, '/alice/files/') ? substr($path, 12) : null);
		$folder->method('get')->willReturnCallback(function (string $path) use ($relative): Node {
			foreach (self::FILES as $id => [$filePath]) {
				if ($filePath === $relative . '/' . $path) {
					return $this->node($id);
				}
			}
			return $path === 'Hidden' ? $this->node(99, '/Hidden') : throw new NotFoundException();
		});
		$folder->method('getById')->willReturnCallback(fn (int $id): array => match (true) {
			$id === 14 => [$this->node($id), $this->node($id, '/Hidden/aliased.txt')],
			isset(self::FILES[$id]) => [$this->node($id)],
			default => [],
		});
		$folder->method('searchBySystemTag')->willReturnCallback(function (string $name, string $uid, int $limit, int $offset) use ($relative): array {
			$this->searches[] = [$relative === '' ? '/' : $relative, $limit, $offset];
			$found = [];
			foreach (self::FILES as $id => [$path, $tags]) {
				$matches = array_filter($tags, fn (string $tag): bool => strcasecmp(self::TAGS[$tag][0], $name) === 0 && (self::TAGS[$tag][1] || $this->admin));
				if ($uid === 'alice' && $matches !== [] && str_starts_with($path, $relative . '/')) {
					$found[] = $this->node($id);
				}
			}
			return array_slice($found, $offset, $limit);
		});
		return $folder;
	}

	/**
	 * @param int $id file ID
	 * @param string|null $path path below the root, the fixed one by default
	 * @return Node a file or, for /Docs and /Hidden, a folder
	 */
	private function node(int $id, ?string $path = null): Node {
		$path ??= self::FILES[$id][0];
		if ($id === 15) {
			return $this->folder('/Docs');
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
