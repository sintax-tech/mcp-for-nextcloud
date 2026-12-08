<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Files\Tagging\ListVisibleTagsHandler;
use OCA\Mcp\Modules\Files\Tools\ListVisibleTags;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use PHPUnit\Framework\TestCase;

/**
 * files_list_visible_tags pages the native catalog of user-visible tags (getAllTags(true)) without the MCP exclusion
 * tags, for administrators too, with the native can_assign of the actor, and fails closed when anything it relies on
 * cannot be read.
 */
final class ListVisibleTagsTest extends TestCase {
	/** @var list<array{string,string,bool,bool}> the instance's tags in native order: ID, name, user-visible, user-assignable */
	private const TAGS = [
		['5', 'Archive', true, true],
		['2', 'Board only', false, false],
		['3', 'Contract', true, false],
		['9', 'Hide from MCP', true, true],
		['7', 'Invoice', true, true],
		['4', 'Secret', false, true],
	];

	/** @var list<array<int,mixed>> every getAllTags call, with its arguments */
	private array $catalogCalls = [];
	/** Whether the exclusion selection can be read. */
	private bool $exclusionsReadable = true;
	/** Whether the native catalog fails. */
	private bool $catalogFails = false;
	/** Whether the native catalog ignores its visibility filter, as a broken backend would. */
	private bool $ignoresFilter = false;
	/** @var list<string> tag IDs canUserAssignTag was asked about */
	private array $assignChecks = [];

	/**
	 * Only getAllTags(true) is read, and the page keeps the native order without invisible and exclusion tags.
	 *
	 * @return void
	 */
	public function testListsTheVisibleTagsInNativeOrderWithoutTheExclusionTags(): void {
		$page = $this->page([]);
		self::assertSame(['order' => 'name', 'offset' => 0, 'limit' => ListVisibleTagsHandler::DEFAULT_LIMIT, 'next_offset' => null, 'tags' => [
			['id' => '5', 'name' => 'Archive', 'user_visible' => true, 'user_assignable' => true, 'can_assign' => true],
			['id' => '3', 'name' => 'Contract', 'user_visible' => true, 'user_assignable' => false, 'can_assign' => false],
			['id' => '7', 'name' => 'Invoice', 'user_visible' => true, 'user_assignable' => true, 'can_assign' => true],
		]], $page);
		self::assertSame([[true, null]], $this->catalogCalls, 'only the native visibility filter, never the whole catalog');
		$this->assertNoHiddenTag(json_encode($page, JSON_THROW_ON_ERROR));
	}

	/**
	 * An administrator gets the same user-visible catalog, with the native can_assign of an administrator.
	 *
	 * @return void
	 */
	public function testAnAdministratorGetsTheSameVisibleCatalog(): void {
		$alice = $this->page([]);
		$admin = $this->page([], 'admin');
		self::assertSame(array_column($alice['tags'], 'id'), array_column($admin['tags'], 'id'));
		self::assertSame([true, true, true], array_column($admin['tags'], 'can_assign'), 'the native permission of the administrator');
		self::assertSame([[true, null], [true, null]], $this->catalogCalls);
	}

	/**
	 * A tag the backend returns although it is invisible is still dropped.
	 *
	 * @return void
	 */
	public function testATagTheBackendReturnsDespiteTheFilterIsStillNotListed(): void {
		$this->ignoresFilter = true;
		$page = $this->page([]);
		self::assertSame(['5', '3', '7'], array_column($page['tags'], 'id'));
		$this->assertNoHiddenTag(json_encode($page, JSON_THROW_ON_ERROR));
	}

	/**
	 * Pages give next_offset and nothing about how many tags exist or were left out; can_assign is asked per page only.
	 *
	 * @return void
	 */
	public function testPagesSayOnlyWhereTheNextOneStarts(): void {
		$first = $this->page(['limit' => 2]);
		self::assertSame([['5', '3'], 2], [array_column($first['tags'], 'id'), $first['next_offset']]);
		$second = $this->page(['limit' => 2, 'offset' => 2]);
		self::assertSame([['7'], null], [array_column($second['tags'], 'id'), $second['next_offset']]);
		$past = $this->page(['limit' => 2, 'offset' => 10]);
		self::assertSame([[], null], [$past['tags'], $past['next_offset']]);
		foreach ([$first, $second, $past] as $page) {
			self::assertSame(['order', 'offset', 'limit', 'next_offset', 'tags'], array_keys($page), 'no total and no count of omitted tags');
		}
		self::assertSame(['5', '3', '7'], $this->assignChecks, 'the native permission is asked only for the tags of each page');
	}

	/**
	 * An exclusion selection that cannot be read fails the call before the catalog is read.
	 *
	 * @return void
	 */
	public function testAnUnreadableExclusionSelectionListsNothing(): void {
		$this->exclusionsReadable = false;
		$this->expectException(PolicyUnavailable::class);
		try {
			$this->page([]);
		} finally {
			self::assertSame([], $this->catalogCalls, 'the catalog is not read without the exclusion selection');
		}
	}

	/**
	 * A failing native catalog fails the call without naming any tag.
	 *
	 * @return void
	 */
	public function testAFailingCatalogListsNothingAndNamesNoTag(): void {
		$this->catalogFails = true;
		try {
			$this->page([]);
			self::fail('A failing catalog answered');
		} catch (\RuntimeException $error) {
			self::assertNotInstanceOf(PolicyUnavailable::class, $error);
			$this->assertNoHiddenTag($error->getMessage());
		}
	}

	/**
	 * An actor without an account is refused before the catalog is read.
	 *
	 * @return void
	 */
	public function testAnUnknownActorIsRefusedBeforeTheCatalog(): void {
		try {
			$this->page([], 'ghost');
			self::fail('An unknown actor was answered');
		} catch (\RuntimeException $error) {
			self::assertSame('Unknown actor', $error->getMessage());
		}
		self::assertSame([], $this->catalogCalls);
	}

	/**
	 * The tool is a read under files.read, with bounded limit and offset and no other argument.
	 *
	 * @return void
	 */
	public function testTheDefinitionIsAReadOfTheExistingFilesGrantWithExplicitPaging(): void {
		$definition = ListVisibleTags::definition();
		self::assertSame(['files_list_visible_tags', 'files', 'read', null, null, false],
			[$definition->name, $definition->module, $definition->operation, $definition->app, $definition->grantAnyOf, $definition->destructiveHint]);
		self::assertSame(['type' => 'object', 'properties' => [
			'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100, 'description' => 'Maximum number of tags in this page.'],
			'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Tags to skip; use the next_offset of the previous page.'],
		], 'additionalProperties' => false], $definition->inputSchema);
		foreach ([['limit' => 0], ['limit' => 501], ['offset' => -1], ['tag' => 'Archive']] as $arguments) {
			try {
				ArgumentValidator::validate($definition->inputSchema, $arguments);
				self::fail('Accepted ' . json_encode($arguments));
			} catch (\OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments
	 * @param string $uid actor
	 * @return array<string,mixed> the decoded page
	 */
	private function page(array $arguments, string $uid = 'alice'): array {
		$tool = new ListVisibleTags(new ListVisibleTagsHandler($this->manager(), $this->users(), $this->guard()));
		$result = $tool->execute(ArgumentValidator::validate(ListVisibleTags::definition()->inputSchema, $arguments), new ToolContext($uid));
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param string $text output or message @return void it names no invisible or exclusion tag */
	private function assertNoHiddenTag(string $text): void {
		foreach (['Board only', 'Secret', 'Hide from MCP', '"2"', '"4"', '"9"'] as $leak) {
			self::assertStringNotContainsString($leak, $text);
		}
	}

	/** @return ISystemTagManager the native catalog: filters by visibility, never writes */
	private function manager(): ISystemTagManager {
		$all = [];
		foreach (self::TAGS as [$id, $name, $visible, $assignable]) {
			$tag = $this->createMock(ISystemTag::class);
			$tag->method('getId')->willReturn($id);
			$tag->method('getName')->willReturn($name);
			$tag->method('isUserVisible')->willReturn($visible);
			$tag->method('isUserAssignable')->willReturn($assignable);
			$all[$id] = $tag;
		}
		$manager = $this->createMock(ISystemTagManager::class);
		$manager->method('getAllTags')->willReturnCallback(function (...$arguments) use ($all): array {
			$this->catalogCalls[] = $arguments;
			if ($this->catalogFails) {
				throw new \RuntimeException('catalog unavailable');
			}
			$visible = $arguments[0] ?? null;
			return $visible === null || $this->ignoresFilter ? $all
				: array_filter($all, static fn (ISystemTag $tag): bool => $tag->isUserVisible() === (bool)$visible);
		});
		$manager->method('canUserAssignTag')->willReturnCallback(function (ISystemTag $tag, ?IUser $user): bool {
			$this->assignChecks[] = $tag->getId();
			return $user !== null && ($user->getUID() === 'admin' || ($tag->isUserVisible() && $tag->isUserAssignable()));
		});
		foreach (['createTag', 'updateTag', 'deleteTags', 'setTagGroups'] as $write) {
			$manager->expects(self::never())->method($write);
		}
		return $manager;
	}

	/** @return IUserManager alice and an administrator; nobody else */
	private function users(): IUserManager {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!in_array($uid, ['alice', 'admin'], true)) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		return $users;
	}

	/** @return FilesAccessGuard the exclusion selection: tag 9, plus a stale ID of no tag */
	private function guard(): FilesAccessGuard {
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('getHiddenTagIds')->willReturnCallback(fn (): array => $this->exclusionsReadable ? ['9', '900'] : []);
		$guard->method('isConfigurationValid')->willReturnCallback(fn (): bool => $this->exclusionsReadable);
		return $guard;
	}
}
