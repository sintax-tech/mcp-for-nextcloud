<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Acl, AclMapper, Assignment, AssignmentMapper, Board, BoardMapper, Card, CardMapper};
use OCA\Deck\Service\{BoardService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot, CardRuleConfig};
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\{DeckCapabilities, DeckMemberBoard, DeckMemberEffects, DeckServiceContext};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Sharing\{MemberPlan, MemberWrite};
use OCA\Mcp\Modules\Deck\Tools\{AddMember, RemoveMember, SetMemberPermissions};
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCP\App\IAppManager;
use OCP\{IAppConfig, IGroup, IGroupManager, ISession, IUser, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Records complete MCP calls and persistent ACL, notification and assignment effects. */
final class DeckMemberEffectsContractTest extends TestCase {
	private EffectsGate $gate;
	private string $title = "Road\u{202E}map";
	private bool $inScope = true;
	private bool $delegated = false;
	private ?int $cardBoard = 7;
	private array $rows = [
		11 => ['id' => 11, 'type' => 0, 'participant' => 'bob'],
		12 => ['id' => 12, 'type' => 0, 'participant' => 'carol'],
		13 => ['id' => 13, 'type' => 1, 'participant' => 'staff'],
	];
	private array $assignments = ['bob' => [70]];
	private array $notifications = [];

	/** @return void Bind the real Deck tools and ACL planner to native storage doubles. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.19.4');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$cap = new DeckCapabilities($apps, 35, static fn (): bool => true);
		$logger = new NullLogger();
		$this->gate->serve(fn (): array => [$this->module($apps, $logger)],
			static fn (): CapabilityRegistry => new CapabilityRegistry([$cap], $logger));
	}

	/** @return iterable<string,array{string,array<string,mixed>}> Each new write has its own transcript. */
	public static function flows(): iterable {
		yield 'add' => ['add_member', ['type' => 'user', 'edit' => true, 'share' => false, 'manage' => true]];
		yield 'set' => ['set_member_permissions', ['acl_id' => 11, 'edit' => true, 'share' => false, 'manage' => false]];
		yield 'remove' => ['remove_member', []];
	}

	/** @param string $name Tool suffix.
	 * @param array<string,mixed> $parameters Tool-specific arguments.
	 * @return void The transcript covers the plan, confirmation, grant, Guests and scope. */
	#[DataProvider('flows')]
	public function testMemberFlow(string $name, array $parameters): void {
		$arguments = fn (): array => ['board_id' => 7] + $parameters + match ($name) {
			'add_member' => ['participant_id' => $this->notifications === [] ? 'dana' : 'eve'],
			'remove_member' => ['acl_id' => isset($this->rows[11]) ? 11 : 12],
			default => [],
		};
		$flow = (new CriticalFlow(str_replace('_', '-', $name), 'deck_' . $name, 'deck', 'share', $arguments,
			fn (): array => ['acl' => $this->rows, 'assignments' => $this->assignments, 'notifications' => $this->notifications]))
			->changing(function (): void { $this->title = 'Changed board'; })
			->hiding(function (): void { $this->inScope = false; }, function (): void { $this->inScope = true; })
			->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $body->result->structuredContent->plan_state]);
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		match ($name) {
			'add_member' => self::assertSame(['dana'], $this->notifications),
			'remove_member' => self::assertSame([false, false, true], [isset($this->rows[11]), isset($this->assignments['bob']), isset($this->rows[13])]),
			default => self::assertTrue($this->rows[11]['permissionEdit']),
		};
	}

	/** @return void Sharing always asks for approval, and Deck limits delegated permissions. */
	public function testDelegateCannotGrantManage(): void {
		$this->delegated = true;
		$args = ['board_id' => 7, 'type' => 'user', 'participant_id' => 'dana', 'edit' => true, 'share' => false, 'manage' => true];
		$plan = $this->gate->call('deck_add_member', $args)['body']->result->structuredContent;
		self::assertFalse($plan->expected->manage);
		self::assertSame(1, $plan->audience_count);
		$confirm = $args + ['confirm' => true, 'plan_state' => $plan->plan_state];
		self::assertTrue($this->gate->call('deck_add_member', $confirm)['body']->result->structuredContent->requiresConfirmation);
		self::assertSame([], $this->notifications);
		$body = $this->gate->call('deck_add_member', $confirm + ['confirm_shared' => true])['body'];
		$receipt = $body->result->structuredContent;
		self::assertTrue($receipt->confirmed ?? false, json_encode($body));
		self::assertTrue($receipt->permissions_adjusted);
		self::assertFalse($receipt->member->permissions->manage);
	}

	/** @return void If Deck cannot place an assignment, the plan refuses before it can hide a removal effect. */
	public function testUnresolvedAssignmentRefusesRemoval(): void {
		$this->cardBoard = null;
		$reply = $this->gate->call('deck_remove_member', ['board_id' => 7, 'acl_id' => 11])['body'];
		self::assertTrue($reply->result->isError);
		self::assertSame(['bob' => [70]], $this->assignments);
		self::assertArrayHasKey(11, $this->rows);
	}

	/** @return void The owner cannot be added, updated or removed through an ACL. */
	public function testOwnerCannotBeChanged(): void {
		$this->rows[20] = ['id' => 20, 'type' => 0, 'participant' => 'alice'];
		$args = ['board_id' => 7, 'acl_id' => 20];
		self::assertTrue($this->gate->call('deck_remove_member', $args)['body']->result->isError);
		self::assertTrue($this->gate->call('deck_set_member_permissions', $args + [
			'edit' => false, 'share' => false, 'manage' => false,
		])['body']->result->isError);
	}

	/** @param IAppManager $apps Enabled native Deck.
	 * @param NullLogger $logger Test logger.
	 * @return DeckModule Module with fresh request-local service context. */
	private function module(IAppManager $apps, NullLogger $logger): DeckModule {
		$native = $this->createStub(ContainerInterface::class);
		$session = $this->createStub(ISession::class);
		$session->method('get')->willReturnMap([['user_id', EffectsGate::USER]]);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback($this->user(...));
		$groups = $this->createStub(IGroupManager::class);
		$group = $this->createStub(IGroup::class);
		$group->method('count')->willReturn(1);
		$group->method('getUsers')->willReturn(['bob' => $this->user('bob')]);
		$groups->method('get')->willReturnMap([['staff', $group]]);
		$native->method('get')->willReturnMap([...$this->native(), [IUserManager::class, $users]]);
		$scope = $this->createStub(DeckObjectScope::class);
		$scope->method('allows')->willReturnCallback(fn (): bool => $this->inScope);
		$services = new DeckServiceContext($native, $session);
		$boards = new DeckMemberBoard($services, $scope);
		$effects = new DeckMemberEffects($services, $users, $groups, $apps);
		$plans = new MemberPlan($boards, $effects, new PlanState($this->gate->config()));
		$write = new MemberWrite($plans, $boards, $effects, $logger);
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturnMap([
			[AddMember::class, new AddMember($write, $plans)], [SetMemberPermissions::class, new SetMemberPermissions($write, $plans)],
			[RemoveMember::class, new RemoveMember($write, $plans)],
		]);
		return new DeckModule($tools, new DeckGuideNotes(new DeckCapabilities($apps, 35, static fn (): bool => true)));
	}

	/** @return list<array{class-string,object}> Native fakes with a persistent per-test ledger. */
	private function native(): array {
		$service = $this->createStub(BoardService::class);
		$service->method('addAcl')->willReturnCallback(function (int $board, int $type, string $user, bool $edit, bool $share, bool $manage): Acl {
			$id = count($this->rows) + 20;
			$this->notifications[] = $user;
			$this->rows[$id] = ['id' => $id, 'type' => $type, 'participant' => $user, 'permissionEdit' => $edit,
				'permissionShare' => $share, 'permissionManage' => $manage && !$this->delegated];
			return new Acl($this->rows[$id]);
		});
		$service->method('updateAcl')->willReturnCallback(function (int $id, bool $edit, bool $share, bool $manage): Acl {
			$this->rows[$id] += ['permissionEdit' => $edit, 'permissionShare' => $share, 'permissionManage' => $manage];
			return new Acl($this->rows[$id]);
		});
		$service->method('deleteAcl')->willReturnCallback(function (int $id): Acl {
			$row = $this->rows[$id];
			unset($this->rows[$id], $this->assignments[$row['participant']]);
			return new Acl($row);
		});
		$board = $this->createStub(BoardMapper::class);
		$board->method('find')->willReturnCallback(fn (): Board => new Board(['id' => 7, 'title' => $this->title,
			'owner' => $this->delegated ? 'carol' : 'alice']));
		$acl = $this->createStub(AclMapper::class);
		$acl->method('findAll')->willReturnCallback(fn (): array => array_map(static fn (array $row): Acl => new Acl($row), array_values($this->rows)));
		$permission = $this->createStub(PermissionService::class);
		$permission->method('checkPermission')->willReturn(true);
		$permission->method('userCan')->willReturnCallback(static fn (array $rows, int $level): bool => $level !== Acl::PERMISSION_MANAGE);
		$assignments = $this->createStub(AssignmentMapper::class);
		$assignments->method('findByParticipant')->willReturnCallback(fn (string $uid): array => array_map(
			static fn (int $id): Assignment => new Assignment(['cardId' => $id]), $this->assignments[$uid] ?? []));
		$card = $this->createStub(CardMapper::class);
		$card->method('findBoardId')->willReturnCallback(fn (): ?int => $this->cardBoard);
		$card->method('find')->willReturn(new Card(['id' => 70, 'title' => "Card\u{202E} title"]));
		$cardRules = $this->createStub(CardProtections::class);
		$cardRules->method('snapshot')->willReturn(CardProtectionSnapshot::fromConfig(new CardRuleConfig($this->createStub(IAppConfig::class))));
		return [[BoardService::class, $service], [BoardMapper::class, $board], [AclMapper::class, $acl],
			[PermissionService::class, $permission], [AssignmentMapper::class, $assignments], [CardMapper::class, $card],
			[CardProtections::class, $cardRules]];
	}

	/** @param string $uid Exact fake account identity.
	 * @return IUser A named local account. */
	private function user(string $uid): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn(ucfirst($uid));
		return $user;
	}
}
