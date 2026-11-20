<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Modules\Files\Reading\FileEntry;
use OCA\Mcp\Modules\Files\Reading\ListFavoritesHandler;
use OCA\Mcp\Modules\Files\Tools\ListFavorites;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use PHPUnit\Framework\TestCase;

/**
 * files_list_favorites pages the actor's own native favorites that MCP may show: a hidden, aliased-hidden, removed or
 * unreadable favorite leaves no name, ID or count, pages count shown favorites only, and an unreadable favorites store
 * fails the call instead of answering an empty list.
 */
final class ListFavoritesTest extends TestCase {
	/** @var array<int,array{string,bool}> file ID => path below the root and readability */
	private const FILES = [
		10 => ['/b-report.txt', true],
		11 => ['/Hidden/secret.txt', true],
		12 => ['/A-plan.md', true],
		13 => ['/aliased.txt', true],
		14 => ['/locked.txt', false],
		15 => ['/Projects', true],
		90000 => ['/Z-late.txt', true],
	];

	private FakeFavorites $native;
	/** Entries described (FileEntry asks NodeAccessInfo once per entry). */
	private int $described = 0;

	/** @return void alice's favorites: every kind of file, a removed one and the root itself */
	protected function setUp(): void {
		$this->native = new FakeFavorites();
		$this->native->favorites = ['alice' => [15, 14, 13, 12, 11, 10, 404, 1], 'bob' => [12]];
	}

	/**
	 * Only reachable favorites come out, in path order, each marked as a favorite.
	 *
	 * @return void
	 */
	public function testOnlyReachableFavoritesAreListedInPathOrder(): void {
		$page = $this->page([]);
		self::assertSame(['/A-plan.md', '/b-report.txt', '/Projects'], array_column($page['files'], 'path'));
		self::assertSame([true, true, true], array_column($page['files'], 'favorite'));
		self::assertSame([0, 50, null], [$page['offset'], $page['limit'], $page['next_offset']]);
		foreach (['secret', 'Hidden', 'aliased', 'locked', '404', '"id"'] as $leak) {
			self::assertStringNotContainsString($leak, json_encode($page, JSON_THROW_ON_ERROR));
		}
		self::assertSame(['files:alice'], $this->native->loads, 'only alice\'s own favorites are read');
	}

	/**
	 * Offsets and next_offset count shown favorites only, with no total.
	 *
	 * @return void
	 */
	public function testPagesCountShownFavoritesOnly(): void {
		$first = $this->page(['limit' => 2]);
		self::assertSame([['/A-plan.md', '/b-report.txt'], 2], [array_column($first['files'], 'path'), $first['next_offset']]);
		$second = $this->page(['limit' => 2, 'offset' => 2]);
		self::assertSame([['/Projects'], null], [array_column($second['files'], 'path'), $second['next_offset']]);
		foreach ([$first, $second] as $page) {
			self::assertSame(['offset', 'limit', 'next_offset', 'files'], array_keys($page));
		}
	}

	/**
	 * Favorites that cannot be read fail the call; nothing is listed and nothing reads as "no favorites".
	 *
	 * @return void
	 */
	public function testUnreadableFavoritesFailTheCall(): void {
		$this->native->failing = ['alice'];
		try {
			$this->page([]);
			self::fail('An unknown favorites state was answered');
		} catch (ToolFailure $error) {
			self::assertSame(FavoriteMessages::unavailable(), $error->getMessage());
		}
	}

	/** @return iterable<string,array{int}> how many favorites that cannot be shown come before the shown ones */
	public static function unshownCounts(): iterable {
		foreach ([0, 999, 1000, 1001, 5000] as $count) {
			yield $count . ' unshown favorites' => [$count];
		}
	}

	/**
	 * Any number of favorites that cannot be shown (removed, or hidden below /Hidden), with lower IDs than a shown one,
	 * leaves the answer exactly the same: they neither push shown favorites out nor show in any field, at the old
	 * thresholds of 1000 and 1001 too.
	 *
	 * @param int $count removed favorites added, with IDs below the shown /Z-late.txt
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unshownCounts')]
	public function testUnshownFavoritesNeverChangeTheAnswer(int $count): void {
		$this->native->favorites['alice'] = [90000, 12];
		$expected = [$this->page(['limit' => 1]), $this->page(['limit' => 1, 'offset' => 1])];
		$this->native->favorites['alice'] = [90000, ...($count === 0 ? [] : range(20, 19 + $count)), 11, 12];
		self::assertSame($expected, [$this->page(['limit' => 1]), $this->page(['limit' => 1, 'offset' => 1])]);
		self::assertSame([['/A-plan.md'], 1, ['/Z-late.txt'], null], [array_column($expected[0]['files'], 'path'), $expected[0]['next_offset'],
			array_column($expected[1]['files'], 'path'), $expected[1]['next_offset']]);
	}

	/**
	 * With thousands of admitted favorites, only the entries of the page are described: one for a page of one, none
	 * past the end, while the order and next_offset still come from every admitted favorite.
	 *
	 * @return void
	 */
	public function testOnlyThePageIsDescribed(): void {
		$this->native->favorites['alice'] = [...range(104999, 100000), 12];
		$first = $this->page(['limit' => 1]);
		self::assertSame([['/A-plan.md'], 1, 1], [array_column($first['files'], 'path'), $first['next_offset'], $this->described]);
		$this->described = 0;
		$second = $this->page(['limit' => 1, 'offset' => 1]);
		self::assertSame([['/many/f100000.txt'], 2, 1], [array_column($second['files'], 'path'), $second['next_offset'], $this->described]);
		$this->described = 0;
		$past = $this->page(['limit' => 1, 'offset' => 5001]);
		self::assertSame([[], null, 0], [$past['files'], $past['next_offset'], $this->described]);
		$last = $this->page(['limit' => 1, 'offset' => 5000]);
		self::assertSame([['/many/f104999.txt'], null], [array_column($last['files'], 'path'), $last['next_offset']]);
	}

	/**
	 * The tool is a read under files.read with explicit, bounded paging.
	 *
	 * @return void
	 */
	public function testTheDefinitionIsAReadOfTheExistingFilesGrant(): void {
		$definition = ListFavorites::definition();
		self::assertSame(['files_list_favorites', 'files', 'read', null, false],
			[$definition->name, $definition->module, $definition->operation, $definition->grantAnyOf, $definition->destructiveHint]);
		self::assertSame(['limit', 'offset'], array_keys($definition->inputSchema['properties']));
		foreach ([['limit' => 0], ['limit' => 201], ['offset' => -1], ['path' => '/']] as $arguments) {
			try {
				ArgumentValidator::validate($definition->inputSchema, $arguments);
				self::fail('Accepted ' . json_encode($arguments));
			} catch (ArgumentValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments
	 * @return array<string,mixed> the decoded page
	 */
	private function page(array $arguments): array {
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('isVisible')->willReturnCallback(static fn (Node $node): bool => !str_contains($node->getPath(), '/Hidden/'));
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturnCallback(fn (string $uid): Folder => $uid === 'alice' ? $this->root() : throw new \OCP\Files\NotPermittedException());
		$access = $this->createMock(NodeAccessInfo::class);
		$access->method('describe')->willReturnCallback(function (): array {
			$this->described++;
			return ['scope' => NodeAccessInfo::PERSONAL];
		});
		$favorites = new FavoriteSet($this->native);
		$handler = new ListFavoritesHandler(new FilesCallContext($roots, $guard), $guard, $favorites, new FileEntry($access, $favorites));
		$result = (new ListFavorites($handler))->execute(ArgumentValidator::validate(ListFavorites::definition()->inputSchema, $arguments), new ToolContext('alice'));
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return Folder alice's root: getById resolves the fixed files, the aliased one also below /Hidden */
	private function root(): Folder {
		$root = $this->createMock(Folder::class);
		$root->method('getId')->willReturn(1);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): ?string => str_starts_with($path, '/alice/files/') ? substr($path, 12) : null);
		$root->method('getById')->willReturnCallback(fn (int $id): array => match (true) {
			$id === 1 => [$root],
			$id === 13 => [$this->node($id, '/aliased.txt'), $this->node($id, '/Hidden/aliased.txt')],
			$id >= 100000 => [$this->node($id, '/many/f' . $id . '.txt')],
			isset(self::FILES[$id]) => [$this->node($id, self::FILES[$id][0])],
			default => [],
		});
		return $root;
	}

	/**
	 * @param int $id file ID
	 * @param string $path path below the root
	 * @return Node a file, or a folder for /Projects
	 */
	private function node(int $id, string $path): Node {
		$node = $this->createMock($path === '/Projects' ? Folder::class : File::class);
		$node->method('getId')->willReturn($id);
		$node->method('getPath')->willReturn('/alice/files' . $path);
		$node->method('getName')->willReturn(basename($path));
		$node->method('isReadable')->willReturn(self::FILES[$id][1] ?? true);
		$node->method('getMimetype')->willReturn('text/plain');
		return $node;
	}
}
