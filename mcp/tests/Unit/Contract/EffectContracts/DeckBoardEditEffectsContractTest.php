<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Acl, AclMapper, Board, BoardMapper, Stack, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService, StackService};
use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot, CardRuleConfig};
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\{DeckCapabilities, DeckServiceContext, ManagedBoard};
use OCA\Mcp\Modules\Deck\Organization\{BoardEditHandler, BoardEditPlan};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Tools\{EditBoard, EditStack, ReorderStacks, SetBoardArchived};
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCP\App\IAppManager;
use OCP\{IAppConfig, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Follows normal MCP calls through confirmation, native admission and read-back. */
final class DeckBoardEditEffectsContractTest extends TestCase {
	private EffectsGate $gate;
	private array $board = ['id' => 7, 'title' => "Work\u{202E}board", 'color' => '111111', 'archived' => false, 'owner' => 'alice'];
	private array $order = [10, 11, 12, 13];
	private array $titles = [10 => 'Inbox', 11 => 'Ready', 12 => 'Doing', 13 => 'Done'];
	private bool $hidden = false;
	private ?PolicyUnavailable $unavailable = null;
	private bool $manage = true;
	private bool $shared = false;
	private int $reorders = 0;
	private ?int $interruptAt = null;

	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.19.4');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$probe = new DeckCapabilities($apps, 35, method_exists(...));
		$this->gate->serve(fn (): array => [$this->module($probe)], static fn (): CapabilityRegistry => new CapabilityRegistry([$probe], new NullLogger()));
	}

	/** @return iterable<string,array{string,array<string,mixed>}> The four write transcripts. */
	public static function operations(): iterable {
		yield 'board' => ['edit_board', ['title' => 'Project', 'color' => '#AABBCC']];
		yield 'archive' => ['set_board_archived', ['archived' => true]];
		yield 'list' => ['edit_stack', ['stack_id' => 10, 'title' => 'Triage']];
		yield 'order' => ['reorder_stacks', ['stack_ids' => [13, 12, 11, 10]]];
	}

	/** @param string $name Tool suffix. @param array<string,mixed> $args Requested change. */
	#[DataProvider('operations')]
	public function testFlow(string $name, array $args): void {
		$tool = 'deck_' . $name;
		$input = ['board_id' => 7] + $args;
		$preview = $this->gate->call($tool, $input)['body']->result;
		self::assertStringContainsString('Work�board', $preview->content[0]->text);
		$flow = (new CriticalFlow(str_replace('_', '-', $name), $tool, 'deck', 'boards',
			$input, fn (): array => [$this->board, $this->titles, $this->order]))
			->changing(function (): void { $this->board['title'] = 'Changed'; })
			->hiding(function (): void { $this->hidden = true; }, function (): void { $this->hidden = false; })
			->confirmingWith(static fn (object $body, array $arguments): array => $arguments + [
				'confirm' => true, 'plan_state' => $body->result->structuredContent->plan_state,
			]);
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
	}

	public function testGuardsAndPartialOrder(): void {
		$tool = 'deck_reorder_stacks';
		$args = ['board_id' => 7, 'stack_ids' => [13, 12, 11, 10]];
		$this->shared = true;
		$plan = $this->gate->call($tool, $args)['body']->result->structuredContent;
		$approval = $args + ['confirm' => true, 'plan_state' => $plan->plan_state];
		self::assertTrue($plan->requiresSharedConfirmation);
		self::assertTrue($this->gate->call($tool, $approval)['body']->result->structuredContent->requiresConfirmation);
		$approval['confirm_shared'] = true;
		$this->manage = false;
		self::assertTrue($this->gate->call($tool, $approval)['body']->result->isError);
		$this->manage = true;
		$this->board['archived'] = true;
		self::assertTrue($this->gate->call($tool, $approval)['body']->result->isError);
		$this->board['archived'] = false;
		$this->order = [10, 11, 12];
		$stale = $this->gate->call($tool, $approval)['body']->result;
		self::assertTrue($stale->isError);
		self::assertStringContainsString('Send each current Deck list ID exactly once', $stale->content[0]->text);
		$this->order[] = 13;
		self::assertSame(0, $this->reorders);

		$this->interruptAt = 2;
		$out = $this->gate->call($tool, $approval)['body']->result->structuredContent;
		self::assertFalse($out->confirmed);
		self::assertTrue($out->partial);
		self::assertSame([13, 10, 11, 12], array_column($out->lists, 'id'));
		self::assertSame($this->order, array_column($out->lists, 'id'));
	}

	/** @return void The protocol keeps scope storage failures available for HTTP 503 handling. */
	public function testUnavailablePolicyStopsBoardPreview(): void {
		$this->unavailable = new PolicyUnavailable('Board scope is unavailable');
		$this->expectExceptionObject($this->unavailable);
		$this->gate->call('deck_edit_board', ['board_id' => 7, 'title' => 'New title']);
	}

	/** @param DeckCapabilities $probe Enabled API. @return DeckModule Real tools around shared per-test storage. */
	private function module(DeckCapabilities $probe): DeckModule {
		$exclusions = $this->createStub(CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturnCallback(function (): array {
			if ($this->unavailable !== null) {
				throw $this->unavailable;
			}
			return $this->hidden ? ['deck.board:7' => true] : [];
		});
		$rules = $this->createStub(CardProtections::class);
		$rules->method('snapshot')->willReturn(CardProtectionSnapshot::fromConfig(new CardRuleConfig($this->createStub(IAppConfig::class))));
		$scope = new BoardScope($this->gate->policy(), $exclusions, $rules);
		$native = $this->createStub(ContainerInterface::class);
		$native->method('get')->willReturnMap($this->native());
		$boards = new ManagedBoard(new DeckServiceContext($native), $scope);
		$plans = new BoardEditPlan($boards, new PlanState($this->gate->config()));
		$handler = new BoardEditHandler($boards, $plans, new NullLogger());
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturnMap(array_map(static fn (string $tool): array => [$tool, new $tool($handler, $plans)],
			[EditBoard::class, EditStack::class, ReorderStacks::class, SetBoardArchived::class]));
		return new DeckModule($tools, new DeckGuideNotes($probe));
	}

	/** @return list<array{class-string,object}> Native service doubles. */
	private function native(): array {
		$boards = $this->createStub(BoardMapper::class);
		$boards->method('findAllForUser')->willReturnCallback(fn (): array => [new Board($this->board)]);
		$acl = $this->createStub(AclMapper::class);
		$acl->method('findAll')->willReturn($this->shared ? [new Acl(['id' => 3, 'participant' => 'bob', 'type' => 0])] : []);
		$permissions = $this->createStub(PermissionService::class);
		$permissions->method('checkPermission')->willReturnCallback(fn ($mapper, int $id, int $permission): bool =>
			$permission === Acl::PERMISSION_MANAGE && $this->manage);
		$stacks = $this->createStub(StackMapper::class);
		$stacks->method('findAll')->willReturnCallback(fn (): array => $this->stacks());
		$boardEffects = $this->createStub(BoardService::class);
		$boardEffects->method('update')->willReturnCallback(function (int $id, string $title, string $color, bool $archived): Board {
			self::assertSame(7, $id);
			$this->board = array_replace($this->board, compact('title', 'color', 'archived'));
			return new Board($this->board);
		});
		$stackEffects = $this->createStub(StackService::class);
		$stackEffects->method('update')->willReturnCallback(function (int $id, string $title, int $boardId, int $order, ?int $deletedAt): Stack {
			self::assertSame([7, array_search($id, $this->order, true), 0], [$boardId, $order, $deletedAt]);
			$this->titles[$id] = $title;
			return $this->stacks()[$order];
		});
		$stackEffects->method('reorder')->willReturnCallback(function (int $id, int $order): array {
			if (++$this->reorders === $this->interruptAt) {
				throw new \RuntimeException('Fixture interruption');
			}
			array_splice($this->order, (int)array_search($id, $this->order, true), 1);
			array_splice($this->order, $order, 0, [$id]);
			return $this->stacks();
		});
		return [[BoardMapper::class, $boards], [StackMapper::class, $stacks], [PermissionService::class, $permissions],
			[AclMapper::class, $acl], [BoardService::class, $boardEffects], [StackService::class, $stackEffects],
			[IUserManager::class, $this->createStub(IUserManager::class)]];
	}

	/** @return list<Stack> Current native order. */
	private function stacks(): array {
		return array_map(fn (int $id, int $order): Stack => new Stack(['id' => $id, 'order' => $order, 'boardId' => 7,
			'title' => $this->titles[$id]]), $this->order, array_keys($this->order));
	}
}
