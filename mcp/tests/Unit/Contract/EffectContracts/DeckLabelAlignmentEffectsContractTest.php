<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Acl, Board, BoardMapper, Label, LabelMapper};
use OCA\Deck\Service\{BoardService, CardService, LabelService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\CardProtections;
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\Alignment\CompareLabelsHandler;
use OCA\Mcp\Modules\Deck\Checking\{BoardScope, ScopedLabelCatalog};
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Editing\{AlignLabelsHandler, AlignLabelsPreview};
use OCA\Mcp\Modules\Deck\Integration\{AlignmentBoards, DeckBoardLabels, DeckCapabilities, DeckServiceContext, LabelAlignmentLock, ParentBoards};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Tools\{AlignLabels, CompareLabels};
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Proves native alignment effects, privacy and partial batch outcomes at the MCP boundary. */
final class DeckLabelAlignmentEffectsContractTest extends TestCase {
	private const REQUEST = ['reference_board_id' => 1, 'board_ids' => [2, 3, 4]];
	private EffectsGate $gate;
	private bool $hidden = false;
	private bool $locked = true;
	private bool $fail = false;
	private bool $revokeDuringWrite = false;
	private bool $changeOwnerDuringWrite = false;
	private array $writes = [];
	private int $inventoryReads = 0;
	private array $readsBeforeWrites = [];
	private array $rows = [
		1 => [10 => ['Due', 'aa0000'], 11 => ['Open', 'aabbcc'], 12 => ['Réview', '111111']],
		2 => [20 => ['Due', 'cccccc'], 21 => [' re view ', '333333'], 22 => ['Extra', '222222']],
		3 => [30 => ['Due', 'aa0000'], 31 => ['Réview', '111111']],
		4 => [],
	];

	/** @return void Start the ordinary protocol with the native Deck bridge and isolated mapper doubles. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$this->gate->policy()->setGlobalEnabled(true);
		$this->gate->policy()->setEligible(EffectsGate::USER, true);
		$this->gate->policy()->setConnected(EffectsGate::USER, true);
		$app = $this->createStub(IAppManager::class);
		$app->method('isEnabledForAnyone')->willReturn(true);
		$app->method('getAppVersion')->willReturn('1.19.4');
		$probe = new DeckCapabilities($app, 35, method_exists(...));
		$this->gate->serve(fn (): array => [$this->module($probe)], static fn (): CapabilityRegistry => new CapabilityRegistry([$probe], new NullLogger()));
	}

	/** @return void Compare equal, changed, absent, similar and extra labels with no writes. */
	public function testComparisonAndRepeat(): void {
		$reply = $this->gate->call('deck_compare_labels', self::REQUEST)['body']->result->structuredContent;
		self::assertSame(['different_color', 'missing', 'similar', 'extra'], array_column($reply->boards[0]->labels, 'status'));
		self::assertSame(['same', 'missing', 'same'], array_column($reply->boards[1]->labels, 'status'));
		self::assertSame('not_checked', $reply->boards[2]->status);
		self::assertObjectNotHasProperty('board', $reply->boards[2]);
		$plan = $this->preview();
		self::assertSame([4], $plan->not_changed);
		self::assertSame(3, $plan->count);
		self::assertTrue($plan->requiresSharedConfirmation);
		$reply = $this->confirm($plan, false);
		self::assertTrue($reply->requiresConfirmation);
		self::assertSame([], $this->writes);
		$reply = $this->confirm($plan);
		self::assertSame(3, $reply->batch->applied);
		self::assertSame([2, 2, 3], array_column($reply->applied, 'board_id'));
		self::assertSame(['Due', 'aa0000'], $this->rows[2][20]);
		self::assertSame([' re view ', '333333'], $this->rows[2][21]);
		$repeat = $this->confirm($this->preview());
		self::assertTrue($repeat->noop);
		self::assertCount(3, $this->writes);
	}

	/** @return void Recolor the exact match while leaving its case variant in place. */
	public function testRecolorKeepsCaseVariant(): void {
		$this->rows[2][23] = ['due', '123456'];
		$plan = $this->preview();
		$this->inventoryReads = 0;
		$receipt = $this->confirm($plan);
		self::assertSame(3, $receipt->batch->applied);
		// Four reads to rebuild the plan, then one to revalidate both boards before the first write.
		self::assertSame(5, $this->readsBeforeWrites[0]);
		self::assertSame(['Due', 'aa0000'], $this->rows[2][20]);
		self::assertSame(['due', '123456'], $this->rows[2][23]);
	}

	/** @return void Detect a new owner on a later board despite stale find() data. */
	public function testFreshOwnerIsCheckedBeforeFollowingWrite(): void {
		$plan = $this->preview();
		$this->changeOwnerDuringWrite = true;
		$receipt = $this->confirm($plan);
		self::assertSame(2, $receipt->batch->applied);
		self::assertSame(1, $receipt->batch->failed);
		self::assertSame(0, $receipt->batch->uncertain);
		self::assertSame(3, $receipt->failed[0]->board_id);
		self::assertCount(2, $this->writes);
	}

	/** @return void A named native label with an invalid color gets a tool refusal. */
	public function testInvalidReferenceColorNamesTheLabel(): void {
		$this->rows[1][11][1] = 'invalid';
		$result = $this->gate->call('deck_align_labels', self::REQUEST)['body']->result;
		self::assertTrue($result->isError);
		self::assertStringContainsString('Reference label Open (#11)', $result->content[0]->text);
		self::assertSame([], $this->writes);
	}

	/** @return void A plan identifies shared targets once and names the variants that need review. */
	public function testPlanNamesSharedBoardAndSimilarLabels(): void {
		$result = $this->gate->call('deck_align_labels', self::REQUEST)['body']->result;
		$text = $result->content[0]->text;
		self::assertSame(1, substr_count($text, '- Shared board of bob: Board 2 (#2).'));
		self::assertStringContainsString('On Board 2 (#2), check similar label names: Réview, re view.', $text);
		self::assertStringContainsString("\n\nExisting card labels", $text);
		$plan = $result->structuredContent;
		self::assertSame([2], array_column($plan->shared, 'id'));
		self::assertObjectNotHasProperty('inexact', $plan->reference);
		self::assertObjectNotHasProperty('inexact', $plan->items[0]);
		self::assertObjectNotHasProperty('inexact', $plan->items[0]->board);
	}

	/** @return void A write with an uncertain outcome leaves later labels pending and records native state. */
	public function testUnverifiedLabelStopsBatch(): void {
		$plan = $this->preview();
		$this->fail = true;
		$reply = $this->confirm($plan);
		self::assertSame(1, $reply->batch->applied);
		self::assertSame(1, $reply->batch->uncertain);
		self::assertSame(1, $reply->batch->not_attempted);
		self::assertSame(1, $reply->uncertain[0]->index);
		self::assertSame(2, $reply->not_attempted[0]->index);
		self::assertSame([20], $this->writes);
		$samples = json_decode((string)file_get_contents(__DIR__ . '/../../Mcp/Activity/incomplete-answers.json'));
		self::assertEquals($samples->deck_align_labels->receipt, $reply);
	}

	/** @return void Loss of a destination stops the write and conceals its receipt references. */
	public function testReceiptConcealsRevokedBoard(): void {
		$plan = $this->preview();
		$this->revokeDuringWrite = true;
		$receipt = $this->confirm($plan);
		self::assertSame(1, $receipt->batch->uncertain);
		self::assertSame([20], $this->writes);
		self::assertObjectNotHasProperty('board_id', $receipt->uncertain[0]);
		self::assertObjectNotHasProperty('label', $receipt->not_attempted[0]);
		self::assertSame(3, $receipt->not_attempted[1]->board_id);
	}

	/** @return void Over-limit batches and disabled locks refuse before native writes. */
	public function testVolumeAndLockGuard(): void {
		$plan = $this->preview();
		$this->locked = false;
		$reply = $this->confirm($plan);
		self::assertSame(1, $reply->batch->failed);
		self::assertStringContainsString('requires active server locking', $reply->message . $reply->stopped);
		foreach (range(40, 70) as $id) {
			$this->rows[1][$id] = ['Label ' . $id, '112233'];
		}
		$refusal = $this->gate->call('deck_align_labels', self::REQUEST)['body']->result;
		self::assertTrue($refusal->isError);
		self::assertStringContainsString('more than 30', $refusal->content[0]->text);
		self::assertSame([], $this->writes);
	}

	/** @return void Record preview, stale confirmation, one write and the grant, Guests and visibility refusals. */
	public function testEffectTranscript(): void {
		$flow = (new CriticalFlow('align-labels', 'deck_align_labels', 'deck', 'labels',
			fn (): array => $this->writes === [] ? self::REQUEST : ['reference_board_id' => 1, 'board_ids' => [5]],
			fn (): array => ['catalogs' => $this->rows, 'writes' => $this->writes]))
			->changing(function (): void { $this->rows[1][10][1] = '121212'; })
			->hiding(function (): void { $this->hidden = true; }, function (): void { $this->hidden = false; })
			->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $body->result->structuredContent->plan_state]);
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		self::assertCount(4, $this->writes);
	}

	/** @return object Signed plan. */
	private function preview(): object {
		return $this->gate->call('deck_align_labels', self::REQUEST)['body']->result->structuredContent;
	}

	/** @param object $plan Signed plan. @param bool $shared Approval of a board owned by somebody else. @return object Result. */
	private function confirm(object $plan, bool $shared = true): object {
		$body = $this->gate->call('deck_align_labels', self::REQUEST + ['confirm' => true, 'confirm_shared' => $shared,
			'plan_state' => $plan->plan_state])['body'];
		self::assertTrue(isset($body->result->structuredContent), json_encode([$body, $this->gate->logged()]));
		return $body->result->structuredContent;
	}

	/** @param DeckCapabilities $probe Native capability. @return DeckModule Real handlers with native fixture state. */
	private function module(DeckCapabilities $probe): DeckModule {
		$native = $this->createStub(ContainerInterface::class);
		$native->method('get')->willReturnMap($this->native());
		$exclusions = $this->createStub(CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturn($this->hidden ? ['deck.board:1' => true] : []);
		$scope = new BoardScope($this->gate->policy(), $exclusions, $this->createStub(CardProtections::class));
		$services = new DeckServiceContext($native);
		$boards = new AlignmentBoards($services, $scope,
			new ScopedLabelCatalog(new DeckBoardLabels($services), $scope, $this->createStub(ParentBoards::class)));
		$plans = new AlignLabelsPreview($boards, new PlanState($this->gate->config()));
		$locks = $this->createStub(ILockingProvider::class);
		$locks->method('isLocked')->willReturn($this->locked);
		$handler = new AlignLabelsHandler($plans, $boards, new RenewedAdmission($this->gate->policy()), new LabelAlignmentLock($locks), new BatchClock());
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturnMap([[AlignLabels::class, new AlignLabels($handler, $plans)],
			[CompareLabels::class, new CompareLabels(new CompareLabelsHandler($boards))]]);
		return new DeckModule($tools, new DeckGuideNotes($probe));
	}

	/** @return list<array{class-string,object}> Native stubs with real single-label write bridge. */
	private function native(): array {
		$board = $this->createStub(BoardMapper::class);
		$cached = [];
		$board->method('find')->willReturnCallback(function (int $id) use (&$cached): Board {
			return $cached[$id] ??= $this->board($id);
		});
		$inventory = fn (): array => array_map($this->board(...), range(1, 5));
		$board->method('findAllForUser')->willReturnCallback(function () use ($inventory): array {
			$this->inventoryReads++;
			return $inventory();
		});
		$service = $this->createStub(BoardService::class);
		$service->method('findAll')->willReturnCallback($inventory);
		$permission = $this->createStub(PermissionService::class);
		$permission->method('checkPermission')->willReturnCallback(fn ($mapper, int $id, int $level): bool =>
			$board->find($id)->getId() !== 4 && !($this->revokeDuringWrite && $this->writes !== [] && $id === 2));
		$labels = $this->createStub(LabelMapper::class);
		$labels->method('findAll')->willReturnCallback(function (int $board): array {
			$entities = [];
			foreach ($this->rows[$board] ?? [] as $id => [$title, $color]) {
				$entities[] = new Label(compact('id', 'title', 'color') + ['boardId' => $board]);
			}
			return $entities;
		});
		$labels->method('findBoardId')->willReturnCallback(static fn (int $id): int => intdiv($id, 10));
		$effects = $this->createStub(LabelService::class);
		$effects->method('create')->willReturnCallback(function (string $title, string $color, int $boardId): Label {
			if ($this->fail) {
				throw new \RuntimeException('Interrupted native write');
			}
			return $this->store(90 + count($this->writes), $title, $color, $boardId);
		});
		$effects->method('update')->willReturnCallback(fn (int $id, string $title, string $color): Label =>
			$this->store($id, $title, $color, intdiv($id, 10)));
		return [[BoardMapper::class, $board], [BoardService::class, $service], [PermissionService::class, $permission],
			[LabelMapper::class, $labels], [LabelService::class, $effects], [CardService::class, $this->createStub(CardService::class)],
			[IUserManager::class, $this->createStub(IUserManager::class)]];
	}

	/** @param int $id Native identity. @return Board Fixture board owned by Alice or another user. */
	private function board(int $id): Board {
		$shared = $id === 2 || ($id === 3 && $this->changeOwnerDuringWrite && $this->writes !== []);
		return new Board(['id' => $id, 'title' => 'Board ' . $id, 'owner' => $shared ? 'bob' : 'alice']);
	}

	/** @param int $id Native label id. @param string $title Label name. @param string $color Color. @param int $boardId Owner board.
	 * @return Label Updated native entity. */
	private function store(int $id, string $title, string $color, int $boardId): Label {
		$this->rows[$boardId][$id] = [$title, $color];
		$this->readsBeforeWrites[] = $this->inventoryReads;
		$this->writes[] = $id;
		return new Label(compact('id', 'title', 'color', 'boardId'));
	}
}
