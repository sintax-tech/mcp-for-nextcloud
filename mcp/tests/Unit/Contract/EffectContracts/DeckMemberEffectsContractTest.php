<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Acl, AclMapper, Assignment, AssignmentMapper, Board, BoardMapper, Card, CardMapper, Stack, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot, CardRuleConfig};
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\{DeckCapabilities, DeckMemberBoard, DeckMemberEffects, DeckServiceContext};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Sharing\{ListMembersHandler, MemberPlan, MemberWrite};
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCA\Mcp\Modules\Deck\Tools\{AddMember, ListMembers, RemoveMember, SetMemberPermissions};
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Share\IManager;
use OCP\{IAppConfig, IGroup, IGroupManager, ISession, IUser, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Records complete MCP calls and persistent ACL, notification and assignment effects. */
final class DeckMemberEffectsContractTest extends TestCase {
	use ReadsWriteOutcome;

	private EffectsGate $gate;
	private string $title = "Road\u{202E}map";
	private bool $inScope = true;
	private bool $delegated = false;
	private bool $missingStack = false;
	private bool $stackReadError = false;
	private bool $orphan = false;
	private bool $listenerFails = false;
	private bool $membershipOnly = false;
	private bool $groupSharing = true;
	private int $groupSize = 1;
	private bool $groupIsOnlyAccess = false;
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
		$preview = $this->gate->call('deck_' . $name, $arguments())['body']->result;
		self::assertStringContainsString('Road�map* (#7)', $preview->content[0]->text);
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
		$reply = $this->gate->call('deck_add_member', $args)['body']->result;
		$plan = $reply->structuredContent;
		self::assertSame('Road�map', $plan->board->title);
		self::assertStringContainsString('Road�map* (#7)', $reply->content[0]->text);
		self::assertStringContainsString('Carol (carol)', $reply->content[0]->text);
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

	/** @return void A card without its stack cannot be affected by native ACL removal. */
	public function testRemovedStackAllowsRemoval(): void {
		$this->missingStack = true;
		$args = ['board_id' => 7, 'acl_id' => 11];
		$plan = $this->gate->call('deck_remove_member', $args)['body']->result->structuredContent;
		self::assertSame([], $plan->assignments_removed);
		$reply = $this->gate->call('deck_remove_member', $args + ['confirm' => true,
			'plan_state' => $plan->plan_state])['body']->result->structuredContent;
		self::assertTrue($reply->confirmed);
		self::assertArrayNotHasKey(11, $this->rows);
	}

	/** @return void An unexpected stack read failure at confirmation leaves the assignment and ACL intact. */
	public function testStackReadFailureRefusesRemoval(): void {
		$args = ['board_id' => 7, 'acl_id' => 11];
		$plan = $this->gate->call('deck_remove_member', $args)['body']->result->structuredContent;
		self::assertSame([70], array_column($plan->assignments_removed, 'id'));
		$this->stackReadError = true;
		$reply = $this->gate->call('deck_remove_member', $args + ['confirm' => true,
			'plan_state' => $plan->plan_state])['body'];
		self::assertTrue($reply->result->isError);
		self::assertSame(['bob' => [70]], $this->assignments);
		self::assertArrayHasKey(11, $this->rows);
	}

	/** @return void Existing rights can be reduced for a disabled account, which still cannot gain access. */
	public function testDisabledAccountCanLoseButNotGainPermissions(): void {
		$this->rows[14] = ['id' => 14, 'type' => 0, 'participant' => 'disabled', 'permissionEdit' => true];
		$args = ['board_id' => 7, 'acl_id' => 14, 'edit' => false, 'share' => false, 'manage' => false];
		$plan = $this->gate->call('deck_set_member_permissions', $args)['body']->result->structuredContent;
		$reply = $this->gate->call('deck_set_member_permissions', $args + ['confirm' => true,
			'plan_state' => $plan->plan_state])['body']->result->structuredContent;
		self::assertTrue($reply->confirmed);
		self::assertFalse($reply->member->permissions->edit);
		self::assertObjectNotHasProperty('changed', $reply);
		$again = $this->gate->call('deck_set_member_permissions', $args)['body']->result->structuredContent;
		$same = $this->gate->call('deck_set_member_permissions', $args + ['confirm' => true,
			'plan_state' => $again->plan_state])['body']->result->structuredContent;
		self::assertSame([true, false], [$same->confirmed, $same->changed]);
		$increase = $this->gate->call('deck_set_member_permissions', ['edit' => true] + $args)['body']->result;
		self::assertTrue($increase->isError);
		self::assertStringContainsString('account is disabled', $increase->content[0]->text);
	}

	/** @return void An orphan contributes no removal effect, including with a large alternate group access. */
	public function testOrphanAndLargeGroupAllowRemoval(): void {
		$this->orphan = true;
		$this->groupSize = 1001;
		$args = ['board_id' => 7, 'acl_id' => 11];
		$plan = $this->gate->call('deck_remove_member', $args)['body']->result->structuredContent;
		self::assertSame([], $plan->assignments_removed);
		self::assertSame('staff', $plan->remaining_access[0]->id);
		$result = $this->gate->call('deck_remove_member', $args + ['confirm' => true,
			'plan_state' => $plan->plan_state])['body']->result->structuredContent;
		self::assertTrue($result->confirmed);
		self::assertArrayNotHasKey(11, $this->rows);
	}

	/** @return void Refusal is specific without exposing unresolved directory data. */
	public function testRecipientAndPolicyRefusals(): void {
		$this->groupSize = 1001;
		$args = ['board_id' => 7, 'edit' => false, 'share' => false, 'manage' => false];
		foreach ([
			['user', 'missing', 'could not be resolved'], ['group', 'missing', 'could not be resolved'],
			['group', 'big', 'too many members'], ['user', 'disabled', 'account is disabled'],
		] as [$type, $id, $message]) {
			$reply = $this->gate->call('deck_add_member', $args + ['type' => $type, 'participant_id' => $id])['body']->result;
			self::assertTrue($reply->isError);
			self::assertStringContainsString($message, $reply->content[0]->text);
		}
		$this->membershipOnly = true;
		$outside = $this->gate->call('deck_add_member', $args + ['type' => 'user', 'participant_id' => 'dana'])['body']->result;
		self::assertStringContainsString('one of your groups', $outside->content[0]->text);
		$allowed = $this->gate->call('deck_add_member', $args + ['type' => 'user', 'participant_id' => 'eve'])['body']->result;
		self::assertTrue($allowed->structuredContent->requiresConfirmation);
		$this->groupSharing = false;
		$group = $this->gate->call('deck_add_member', $args + ['type' => 'group', 'participant_id' => 'big'])['body']->result;
		self::assertStringContainsString('Sharing with groups is turned off', $group->content[0]->text);
	}

	/** @return void The group manager can remove their last ACL and receive the receipt. */
	public function testRemovingOwnAccessStillReturnsReceipt(): void {
		$this->delegated = true;
		$this->groupIsOnlyAccess = true;
		$args = ['board_id' => 7, 'acl_id' => 13];
		$plan = $this->gate->call('deck_remove_member', $args)['body']->result->structuredContent;
		self::assertTrue($plan->loses_board_access);
		$receipt = $this->gate->call('deck_remove_member', $args + ['confirm' => true, 'confirm_shared' => true,
			'plan_state' => $plan->plan_state])['body']->result->structuredContent;
		self::assertTrue($receipt->confirmed);
		self::assertTrue($receipt->lost_board_access);
		self::assertArrayNotHasKey(13, $this->rows);
	}

	/** @return void ACL names are visible text and both lists share an offset. */
	public function testMemberListPaginates(): void {
		$first = $this->gate->call('deck_list_members', ['board_id' => 7, 'limit' => 2])['body']->result->structuredContent;
		self::assertSame([11, 12], array_column($first->members, 'acl_id'));
		self::assertSame('Bob', $first->members[0]->display_name);
		$second = $this->gate->call('deck_list_members', ['board_id' => 7, 'limit' => 2,
			'offset' => $first->next_offset])['body']->result->structuredContent;
		self::assertSame([13], array_column($second->members, 'acl_id'));
		self::assertNull($second->next_offset);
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

	/** @return void A listener that fails after Deck stored the member change leaves an unconfirmed receipt. */
	public function testAChangeWhoseListenerFailsIsUnconfirmed(): void {
		$this->listenerFails = true;
		$target = ['board_id' => 7, 'acl_id' => 11];
		foreach (['deck_set_member_permissions' => ['edit' => true, 'share' => false, 'manage' => false], 'deck_remove_member' => []] as $tool => $change) {
			$args = $target + $change;
			$plan = $this->gate->call($tool, $args)['body']->result->structuredContent;
			$answer = self::incompleteAnswer(fn (): array => json_decode((string)json_encode($this->gate->call($tool,
				$args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan->plan_state])['body']->result), true));
			self::assertFalse(json_decode($answer['content'][0]['text'], true)['confirmed'], $tool);
		}
		self::assertArrayNotHasKey(11, $this->rows);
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
		$group->method('count')->willReturn($this->groupSize);
		$group->method('getUsers')->willReturn(['bob' => $this->user('bob')]);
		$groups->method('get')->willReturnMap([['staff', $group], ['big', $group]]);
		$groups->method('isInGroup')->willReturnCallback(fn (string $uid, string $group): bool =>
			$group === 'staff' && ($uid === 'bob' || ($uid === 'alice' && $this->groupIsOnlyAccess)));
		$groups->method('getUserGroupIds')->willReturnCallback(static fn (IUser $user): array =>
			in_array($user->getUID(), ['alice', 'eve'], true) ? ['staff'] : []);
		$policy = $this->createStub(IManager::class);
		$policy->method('shareApiEnabled')->willReturn(true);
		$policy->method('allowGroupSharing')->willReturn($this->groupSharing);
		$policy->method('shareWithGroupMembersOnly')->willReturn($this->membershipOnly);
		$native->method('get')->willReturnMap([...$this->native(), [IUserManager::class, $users]]);
		$scope = $this->createStub(DeckObjectScope::class);
		$scope->method('allows')->willReturnCallback(fn (): bool => $this->inScope);
		$services = new DeckServiceContext($native, $session);
		$boards = new DeckMemberBoard($services, $scope);
		$effects = new DeckMemberEffects($services, $users, $groups, $apps, new ShareAudienceRules($policy, $users, $groups));
		$plans = new MemberPlan($boards, $effects, new PlanState($this->gate->config()));
		$write = new MemberWrite($plans, $boards, $effects, $logger);
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturnMap([
			[AddMember::class, new AddMember($write, $plans)], [SetMemberPermissions::class, new SetMemberPermissions($write, $plans)],
			[RemoveMember::class, new RemoveMember($write, $plans)],
			[ListMembers::class, new ListMembers(new ListMembersHandler($boards, $effects))],
		]);
		return new DeckModule($tools, new DeckGuideNotes(new DeckCapabilities($apps, 35, static fn (): bool => true)));
	}

	/** @return void Runs what Deck runs after storing a member change. */
	private function listener(): void {
		if ($this->listenerFails) {
			throw new \RuntimeException('Member listener failed');
		}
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
			$this->rows[$id] = array_replace($this->rows[$id], ['permissionEdit' => $edit, 'permissionShare' => $share, 'permissionManage' => $manage]);
			$this->listener();
			return new Acl($this->rows[$id]);
		});
		$service->method('deleteAcl')->willReturnCallback(function (int $id): Acl {
			$row = $this->rows[$id];
			unset($this->rows[$id], $this->assignments[$row['participant']]);
			$this->listener();
			return new Acl($row);
		});
		$board = $this->createStub(BoardMapper::class);
		$board->method('find')->willReturnCallback(fn (): Board => new Board(['id' => 7, 'title' => $this->title,
			'owner' => $this->delegated ? 'carol' : 'alice']));
		$acl = $this->createStub(AclMapper::class);
		$acl->method('findAll')->willReturnCallback(fn (): array => array_map(static fn (array $row): Acl => new Acl($row), array_values($this->rows)));
		$permission = $this->createStub(PermissionService::class);
		$permission->method('checkPermission')->willReturnCallback(function (): bool {
			if ($this->groupIsOnlyAccess && !isset($this->rows[13])) {
				throw new \OCA\Deck\NoPermissionException();
			}
			return true;
		});
		$permission->method('userCan')->willReturnCallback(static fn (array $rows, int $level): bool => $level !== Acl::PERMISSION_MANAGE);
		$assignments = $this->createStub(AssignmentMapper::class);
		$assignments->method('findByParticipant')->willReturnCallback(fn (string $uid): array => array_map(
			static fn (int $id): Assignment => new Assignment(['cardId' => $id]), $this->assignments[$uid] ?? []));
		$card = $this->createStub(CardMapper::class);
		$card->method('find')->willReturnCallback(fn (): Card => $this->orphan ? throw new DoesNotExistException('Removed card')
			: new Card(['id' => 70, 'stackId' => 9, 'title' => "Card\u{202E} title"]));
		$stack = $this->createStub(StackMapper::class);
		$stack->method('find')->willReturnCallback(fn (): Stack => match (true) {
			$this->stackReadError => throw new \RuntimeException('Stack read failed'),
			$this->missingStack => throw new DoesNotExistException('Removed stack'),
			default => new Stack(['id' => 9, 'boardId' => 7]),
		});
		$cardRules = $this->createStub(CardProtections::class);
		$cardRules->method('snapshot')->willReturn(CardProtectionSnapshot::fromConfig(new CardRuleConfig($this->createStub(IAppConfig::class))));
		return [[BoardService::class, $service], [BoardMapper::class, $board], [AclMapper::class, $acl],
			[PermissionService::class, $permission], [AssignmentMapper::class, $assignments], [CardMapper::class, $card],
			[StackMapper::class, $stack], [CardProtections::class, $cardRules]];
	}

	/** @param string $uid Exact fake account identity.
	 * @return IUser|null A named local account, when present. */
	private function user(string $uid): ?IUser {
		if ($uid === 'missing') {
			return null;
		}
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($uid !== 'disabled');
		$user->method('getDisplayName')->willReturn(ucfirst($uid));
		return $user;
	}
}
