<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Deck\Db\{Board, Card, CardMapper, Stack, StackMapper};
use OCA\Deck\Service\{BoardService, CardService, PermissionService};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Dependencies\DependencyChange;
use OCA\Mcp\Modules\Deck\Failures\DeckConflictException;
use OCA\Mcp\Modules\Deck\Integration\DeckServiceGateway;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use OCA\Mcp\Modules\Deck\Integration\ScopedDeckGateway;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/**
 * Review B and C (Codex) of SC-DK, over the real native dependency gateway: the plan of a dependency change and the
 * check right before the native write see the same scope-narrowed state. Cards 1–9 are on board 7 (inside the scope),
 * cards 80–89 on board 8 (readable in Deck, outside the scope). A relation or an acyclic branch outside the scope
 * neither changes the plan nor blocks the write; the cycle check itself stays native.
 */
final class ScopedDependencyWriteTest extends TestCase {
	/** @var array<string, object> */
	private array $services = [];
	/** @var array<int, list<int>> native outgoing relations */
	private array $edges = [];
	/** @var array<int, array<string, mixed>> card fields by id */
	private array $fields = [];
	private ScopedDeckGateway $gateway;

	protected function setUp(): void {
		foreach ([CardMapper::class, StackMapper::class, CardService::class, BoardService::class, PermissionService::class, \OCP\IUserManager::class] as $class) {
			$this->services[$class] = $this->createMock($class);
		}
		$board = static fn (int $card): int => $card >= 80 ? 8 : 7;
		$this->services[CardMapper::class]->method('find')->willReturnCallback(fn ($id): Card => new Card(($this->fields[$id] ?? []) + ['id' => $id, 'stackId' => $board($id) * 10, 'title' => 'Card ' . $id]));
		$this->services[CardMapper::class]->method('findBoardId')->willReturnCallback(static fn ($id): int => $board((int)$id));
		$this->services[CardMapper::class]->method('findDependenciesForCards')->willReturnCallback(fn (array $ids): array => [$ids[0] => $this->edges[$ids[0]] ?? []]);
		$this->services[StackMapper::class]->method('findAll')->willReturnCallback(static fn ($boardId): array => [new Stack(['id' => $boardId * 10, 'boardId' => $boardId])]);
		$this->services[BoardService::class]->method('findAll')->willReturn([new Board(['id' => 7, 'owner' => 'alice', 'title' => 'Inside']), new Board(['id' => 8, 'owner' => 'alice', 'title' => 'Outside'])]);
		$this->services[PermissionService::class]->method('checkPermission')->willReturn(true);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn ($id) => $this->services[$id]);
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->with('alice', 'deck')->willReturn(['7']);
		$parents = $this->createMock(ParentBoards::class);
		$parents->method('ofCard')->willReturnCallback(static fn (string $u, int $id): int => $board($id));
		$this->gateway = new ScopedDeckGateway(new DeckServiceGateway(new \OCA\Mcp\Tests\Unit\Modules\Deck\CardProtectionContainer($container, new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this)), $this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class)), new BoardScope($policy, exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this)), $parents);
	}

	/** @return array<string, mixed> the plan snapshot the preview signs */
	private function plan(): array {
		return DependencyChange::snapshot($this->gateway->dependencyChangeState('alice', 1, 2, true));
	}

	public function testTheSignedPlanNamesNoCardOutsideTheScope(): void {
		$this->edges = [1 => [3, 80], 2 => [81], 81 => [4]];
		$plan = $this->plan();
		$this->assertSame([3], array_column($plan['relations'], 'id'));
		// Card 4 is inside but reachable only through card 81 outside: the narrowed graph keeps what the root reaches
		// through cards inside, so no path through a hidden card is suggested.
		$this->assertSame([2], array_column($plan['graph']['nodes'], 'id'));
		$this->assertSame([], array_filter($plan['graph']['edges'], static fn (array $e): bool => $e['originId'] >= 80 || $e['targetId'] >= 80));
	}

	public function testAChangeOutsideTheScopeNeverChangesThePlan(): void {
		$this->edges = [1 => [3, 80], 2 => [81]];
		$before = $this->plan();
		$this->fields[80] = ['title' => 'Renamed outside'];
		$this->edges[1] = [3, 80, 82];
		$this->edges[81] = [83];
		$this->assertSame($before, $this->plan(), 'activity outside the scope is not a PlanChanged');
	}

	public function testAddingWithAnAcyclicBranchOutsideWritesOnce(): void {
		$this->edges = [1 => [80], 2 => [81], 81 => [82]];
		$expected = $this->plan();
		$this->services[CardService::class]->expects($this->once())->method('assignDependentCard')->with(1, 2)->willReturn(new Card());
		$this->gateway->changeDependency('alice', 1, 2, true, $expected);
	}

	public function testAChangeInsideTheScopeStillRefusesTheWrite(): void {
		$this->edges = [1 => [80], 2 => []];
		$expected = $this->plan();
		$this->edges[2] = [3];
		$this->services[CardService::class]->expects($this->never())->method('assignDependentCard');
		$this->expectException(DeckConflictException::class);
		$this->gateway->changeDependency('alice', 1, 2, true, $expected);
	}
}
