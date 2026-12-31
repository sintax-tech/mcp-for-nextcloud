<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Board, BoardMapper, Card, CardMapper, Stack, StackMapper};
use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\Service\{BoardService, CardService, ConfigService, PermissionService, StackService};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardProtections, CardProtectionSnapshot, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\{CardReferenceFilter, DeckBoards, DeckCapabilities, DeckCardCounts, DeckOwnership, DeckServiceContext, DeckStacks, DeckUndo, DeckTrash, TrashProtection, TrashRetention};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Tools\{ListArchived, ListDeleted, RestoreItem};
use OCA\Mcp\Modules\Deck\Trash\{ListTrashHandler, RestoreItemHandler, RestoreItemPreview};
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

final class DeckTrashEffectsContractTest extends TestCase {
	use ReadsWriteOutcome;

	private const DELETED = 1800000000;
	private EffectsGate $gate;
	private int $seconds = 10800;
	private int $time = self::DELETED + 60;
	private bool $hidden = false;
	private ?PolicyUnavailable $unavailable = null;
	private bool $shared = false;
	private bool $canEdit = true;
	private bool $protected = false;
	private int $parentDeleted = 0;
	private bool $listenerFails = false;
	private array $cards = [70 => self::DELETED, 72 => self::DELETED];

	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.19.4');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$capabilities = new DeckCapabilities($apps, 35, static fn (string $class, string $member): bool =>
			$class === CardService::class ? method_exists(TrashContractCardService::class, $member) : method_exists($class, $member));
		$this->gate->serve(fn (): array => [$this->module($capabilities)],
			static fn (): CapabilityRegistry => new CapabilityRegistry([$capabilities], new NullLogger()));
	}

	public function testRestoreFlow(): void {
		$flow = (new CriticalFlow('restore-item', 'deck_restore_item', 'deck', 'delete',
			fn (): array => ['type' => 'card', 'id' => $this->cards[70] > 0 ? 70 : 72], fn (): array => $this->cards))
			->changing(function (): void { $this->seconds = 14400; })
			->hiding(function (): void { $this->hidden = true; }, function (): void { $this->hidden = false; })
			->confirmingWith(static fn (object $body, array $args): array =>
				$args + ['confirm' => true, 'plan_state' => $body->result->structuredContent->plan_state]);
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		self::assertSame([70 => 0, 72 => self::DELETED], $this->cards);
	}

	public function testParentAndSharedApproval(): void {
		$this->shared = true;
		$this->parentDeleted = self::DELETED - 400;
		$args = ['type' => 'card', 'id' => 70];
		$result = $this->gate->call('deck_restore_item', $args)['body']->result;
		self::assertTrue($result->isError);
		self::assertStringContainsString('Restore the list *Sprint* (#8) first.', $result->content[0]->text);
		self::assertObjectNotHasProperty('structuredContent', $result);
		$this->parentDeleted = 0;
		$changed = $this->gate->call('deck_restore_item', $args)['body']->result;
		self::assertTrue($changed->structuredContent->requiresConfirmation);
		$approval = $args + ['confirm' => true, 'plan_state' => $changed->structuredContent->plan_state];
		self::assertTrue($this->gate->call('deck_restore_item', $approval)['body']->result->structuredContent->requiresConfirmation);
		self::assertSame(self::DELETED, $this->cards[70]);
		$done = $this->gate->call('deck_restore_item', $approval + ['confirm_shared' => true])['body']->result->structuredContent;
		self::assertTrue($done->confirmed);
		self::assertSame(gmdate(DATE_ATOM, self::DELETED + $this->seconds), $done->restore_until);
	}

	/** @return void A listener that fails after Deck stored the restore leaves an unconfirmed receipt. */
	public function testARestoreWhoseListenerFailsIsUnconfirmed(): void {
		$args = ['type' => 'card', 'id' => 70];
		$plan = $this->gate->call('deck_restore_item', $args)['body']->result->structuredContent;
		$this->listenerFails = true;
		$answer = self::incompleteAnswer(fn (): array => json_decode((string)json_encode($this->gate->call('deck_restore_item',
			$args + ['confirm' => true, 'plan_state' => $plan->plan_state])['body']->result), true));
		self::assertFalse($answer['structuredContent']['confirmed']);
		self::assertSame(0, $this->cards[70]);
	}

	public function testArchivePaginationAndExpiredRestore(): void {
		$result = $this->gate->call('deck_list_archived', ['board_id' => 7, 'limit' => 1])['body']->result->structuredContent;
		self::assertSame([90], array_column($result->items, 'id'));
		self::assertSame(1, $result->next_offset);
		$result = $this->gate->call('deck_list_archived', ['board_id' => 7, 'limit' => 1, 'offset' => 1])['body']->result->structuredContent;
		self::assertSame([91], array_column($result->items, 'id'));
		self::assertNull($result->next_offset);
		$this->time = self::DELETED + $this->seconds;
		$list = $this->gate->call('deck_list_deleted', ['board_id' => 7])['body']->result->structuredContent;
		self::assertTrue($list->items[0]->expired);
		$args = ['type' => 'card', 'id' => 70];
		$plan = $this->gate->call('deck_restore_item', $args)['body']->result;
		self::assertStringContainsString('has passed', $plan->content[0]->text);
		self::assertStringContainsString('America/Sao\_Paulo', $plan->content[0]->text);
		$done = $this->gate->call('deck_restore_item', $args + ['confirm' => true,
			'plan_state' => $plan->structuredContent->plan_state])['body']->result;
		self::assertTrue($done->structuredContent->confirmed);
	}

	public function testProtectedCardsAndReadOnlyActorsCannotRestore(): void {
		$args = ['type' => 'card', 'id' => 70];
		$plan = $this->gate->call('deck_restore_item', $args)['body']->result->structuredContent;
		$confirm = $args + ['confirm' => true, 'plan_state' => $plan->plan_state];
		$this->protected = true;
		$list = $this->gate->call('deck_list_deleted', ['board_id' => 7])['body']->result->structuredContent;
		self::assertSame([72], array_column($list->items, 'id'));
		self::assertTrue($this->gate->call('deck_restore_item', $confirm)['body']->result->isError);
		$this->protected = false;
		$this->canEdit = false;
		self::assertTrue($this->gate->call('deck_restore_item', $confirm)['body']->result->isError);
		self::assertSame(self::DELETED, $this->cards[70]);
	}

	public function testExistingDeleteOmitsDeadlineWhenNativeRetentionIsUnavailable(): void {
		$native = $this->createStub(ContainerInterface::class);
		$native->method('get')->willReturn(new \stdClass());
		$retention = new TrashRetention(new DeckServiceContext($native), $this->createStub(ITimeFactory::class));
		self::assertSame(['recoverable' => true], $retention->forDelete());
		self::assertSame([], $retention->forDelete(self::DELETED));
	}

	/** @return iterable<array{string,array<string,mixed>}> Trash and archive tools that read the board scope. */
	public static function policyReads(): iterable {
		yield 'restore preview' => ['deck_restore_item', ['type' => 'card', 'id' => 70]];
		yield 'archive' => ['deck_list_archived', ['board_id' => 7]];
		yield 'board trash' => ['deck_list_deleted', ['board_id' => 7]];
		yield 'own trash' => ['deck_list_deleted', []];
	}

	/** @param string $tool Exact capability. @param array<string,mixed> $arguments Scoped target.
	 * @return void Unavailable policy is propagated to the HTTP adapter. */
	#[DataProvider('policyReads')]
	public function testUnavailablePolicyIsPropagated(string $tool, array $arguments): void {
		$this->unavailable = new PolicyUnavailable('Board scope is unavailable');
		$this->expectExceptionObject($this->unavailable);
		$this->gate->call($tool, $arguments);
	}

	private function module(DeckCapabilities $capabilities): DeckModule {
		$native = $this->createStub(ContainerInterface::class);
		$native->method('get')->willReturnMap($this->native());
		$services = new DeckServiceContext($native);
		$cards = $this->createStub(CardProtections::class);
		$app = $this->createStub(\OCP\IAppConfig::class);
		$app->method('hasKey')->willReturn($this->protected);
		$app->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument([],
			[new CardAdministrativeRule(str_repeat('a', 32), '70', 1)])));
		$config = new CardRuleConfig($app);
		$cards->method('snapshot')->willReturn(CardProtectionSnapshot::fromConfig($config));
		$excluded = $this->createStub(CollectionExclusions::class);
		$excluded->method('snapshot')->willReturnCallback(function (): array {
			if ($this->unavailable !== null) {
				throw $this->unavailable;
			}
			return $this->hidden ? ['deck.board:7' => true] : [];
		});
		$scope = new BoardScope($this->gate->policy(), $excluded, $cards);
		$counts = new DeckCardCounts($services);
		$boards = new DeckBoards($services, $counts);
		$undo = new DeckUndo($services, $counts, new DeckOwnership($services), $boards, new DeckStacks($services, new CardReferenceFilter($services), $counts));
		$trash = new DeckTrash($services, $scope, $boards, new TrashProtection($services), $undo);
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getTime')->willReturn($this->time);
		$retention = new TrashRetention($services, $clock);
		$tools = $this->createStub(ContainerInterface::class);
		$prefs = $this->createStub(\OCP\IConfig::class);
		$prefs->method('getUserValue')->willReturn('America/Sao_Paulo');
		$timezones = new \OCA\Mcp\Platform\Time\UserTimezone($prefs);
		$planner = new RestoreItemPreview($trash, $retention, $services, new PlanState($this->gate->config()), $timezones);
		$listing = new ListTrashHandler($trash, $retention, $timezones);
		$tools->method('get')->willReturnMap([[RestoreItem::class, new RestoreItem(
			new RestoreItemHandler($trash, $planner, new NullLogger()), $planner)],
			[ListArchived::class, new ListArchived($listing)], [ListDeleted::class, new ListDeleted($listing)]]);
		return new DeckModule($tools, new DeckGuideNotes($capabilities));
	}

	private function native(): array {
		$card = $this->createStub(CardMapper::class);
		$card->method('find')->willReturnCallback($this->card(...));
		$stack = $this->createStub(StackMapper::class);
		$stack->method('findStackFromCardId')->willReturn(new Stack(['id' => 8, 'boardId' => 7, 'title' => 'Sprint',
			'deletedAt' => $this->parentDeleted]));
		$board = $this->createStub(BoardMapper::class);
		$board->method('find')->willReturn(new Board(['id' => 7, 'title' => 'Roadmap', 'owner' => $this->shared ? 'carol' : 'alice']));
		$config = $this->createStub(ConfigService::class);
		$config->method('getTrashRetention')->willReturn($this->seconds);
		$permission = $this->createStub(PermissionService::class);
		$permission->method('checkPermission')->willReturn($this->canEdit);
		$cards = $this->createStub(TrashContractCardService::class);
		$cards->method('fetchDeleted')->willReturn(array_map($this->card(...), array_keys($this->cards)));
		$cards->method('update')->willReturnCallback(function (int $id, string $title, int $stackId, string $type, string $owner,
			string $description, int $order, ?string $due, ?int $deletedAt, ?bool $archived, OptionalNullableValue $done, ?string $start): Card {
			self::assertSame(['Saved description', 8, 3, '2030-01-12T12:00:00+00:00', '2030-01-10T10:00:00+00:00', null, 0],
				[$description, $stackId, $order, $due, $start, $archived, $deletedAt]);
			self::assertSame('2030-01-11T12:00:00+00:00', $done->getValue());
			$this->cards[$id] = $deletedAt;
			if ($this->listenerFails) {
				throw new \RuntimeException('Card listener failed');
			}
			return $this->card($id);
		});
		$stacks = $this->createStub(StackService::class);
		$stacks->method('findAllArchived')->willReturn([new Stack(['id' => 8, 'cards' => [
			new Card(['id' => 91, 'stackId' => 8]), new Card(['id' => 90, 'stackId' => 8]),
		]])]);
		return [[ConfigService::class, $config], [PermissionService::class, $permission], [BoardMapper::class, $board],
			[BoardService::class, $this->createStub(BoardService::class)], [StackMapper::class, $stack], [CardMapper::class, $card],
			[StackService::class, $stacks], [CardService::class, $cards], [IUserManager::class, $this->createStub(IUserManager::class)]];
	}

	private function card(int $id): Card {
		return new Card(['id' => $id, 'title' => "Review\u{202E} card", 'stackId' => 8, 'owner' => 'alice', 'order' => 3,
			'description' => 'Saved description', 'deletedAt' => $this->cards[$id], 'duedate' => new \DateTime('2030-01-12T12:00:00Z'),
			'startdate' => new \DateTime('2030-01-10T10:00:00Z'), 'done' => new \DateTime('2030-01-11T12:00:00Z')]);
	}
}

/** Deck 1.19.4 update shape, alongside the older stub used by existing contracts. */
class TrashContractCardService extends CardService {
	public function update(int $id, string $title, int $stackId, string $type, string $owner, string $description = '',
		int $order = 0, ?string $duedate = null, ?int $deletedAt = null, ?bool $archived = null,
		?OptionalNullableValue $done = null, ?string $startdate = null, ?OptionalNullableValue $color = null): Card {
		throw new \LogicException('Stub: expected a PHPUnit double');
	}
}
