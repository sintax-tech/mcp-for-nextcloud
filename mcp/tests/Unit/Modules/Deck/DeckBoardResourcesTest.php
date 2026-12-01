<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Service\PermissionService;
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use OCA\Mcp\Modules\Deck\Integration\DeckBoardResources;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * SC-DK: the boards an administrator may name in the Deck scope of a target user, from Deck itself for that user and
 * independent of MCP grants and scope: board id and title only, never a card. Deleted boards are not candidates; a
 * board the user can no longer read is reported as not found; a native failure is thrown, never an empty list.
 */
final class DeckBoardResourcesTest extends TestCase {
	/** @var list<array{string, mixed}> */
	private array $calls = [];

	private function resources(?\Throwable $failure = null): DeckScopeResources {
		$boards = $this->createMock(BoardMapper::class);
		$boards->method('findAllForUser')->willReturnCallback(function (string $uid, ?int $since = null, bool $archived = true) use ($failure): array {
			$this->calls[] = ['findAllForUser', $uid];
			if ($failure !== null) {
				throw $failure;
			}
			return $uid !== 'bob' ? [] : [
				new Board(['id' => 7, 'title' => 'Roadmap', 'deletedAt' => 0]),
				new Board(['id' => 8, 'title' => 'Archive', 'archived' => true, 'deletedAt' => 0]),
				new Board(['id' => 9, 'title' => 'Gone', 'deletedAt' => 1700000000]),
			];
		});
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('getPermissions')->willReturnCallback(function (int $boardId, ?string $uid = null) use ($failure): array {
			$this->calls[] = ['getPermissions', $uid];
			if ($failure !== null) {
				throw $failure;
			}
			return [Acl::PERMISSION_READ => $uid === 'bob' && in_array($boardId, [7, 8], true)];
		});
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $class): object => match ($class) {
			BoardMapper::class => $boards, PermissionService::class => $permissions,
		});
		return new DeckBoardResources($container);
	}

	public function testCandidatesAreTheTargetUsersBoardsWithoutDeletedOnesOrCards(): void {
		$listing = $this->resources()->candidates('bob', 'deck', null);
		$this->assertSame([
			['id' => '7', 'name' => 'Roadmap', 'path' => null, 'excluded' => false],
			['id' => '8', 'name' => 'Archive', 'path' => null, 'excluded' => false],
		], $listing['items']);
		$this->assertNull($listing['parent']);
		$this->assertSame([['findAllForUser', 'bob']], $this->calls, 'listed for the target user, never the session');
	}

	public function testBoardsHaveNoParent(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->resources()->candidates('bob', 'deck', '7');
	}

	public function testOnlyBoardsTheTargetUserReadsAreReachable(): void {
		$resources = $this->resources();
		$this->assertSame(['9', '10'], $resources->inaccessible('bob', 'deck', ['7', '9', '8', '10']));
		$this->assertSame(['7'], $resources->inaccessible('carol', 'deck', ['7']));
		$this->assertSame(['7' => ['id' => '7', 'name' => 'Roadmap', 'path' => null, 'excluded' => false]], $resources->named('bob', 'deck', ['7', '10']));
	}

	public function testANativeFailureIsThrownNeverAnEmptyAnswer(): void {
		foreach ([fn (DeckScopeResources $r) => $r->candidates('bob', 'deck', null), fn (DeckScopeResources $r) => $r->inaccessible('bob', 'deck', ['7']),
			fn (DeckScopeResources $r) => $r->named('bob', 'deck', ['7'])] as $index => $call) {
			try {
				$call($this->resources(new \RuntimeException('Deck down')));
				$this->fail("Failure answered in case $index");
			} catch (\RuntimeException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
