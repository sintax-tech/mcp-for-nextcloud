<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Deck\Db\{Acl, AclMapper, Assignment, AssignmentMapper, Board, BoardMapper, Card, CardMapper, Label, LabelMapper, Stack, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot, CardRuleConfig};
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Cloning\{BoardCloneAudience, BoardCloneHandler, BoardClonePreview, BoardCloneReceipt};
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\{BoardCloneContents, DeckBoardClone, DeckCapabilities, DeckMemberBoard, DeckMemberEffects, DeckServiceContext};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Tools\CloneBoard;
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCP\App\IAppManager;
use OCP\L10N\IFactory;
use OCP\Share\IManager;
use OCP\{IAppConfig, IGroup, IGroupManager, IL10N, IUser, IUserManager};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';
require_once __DIR__ . '/../../Tools/Deck/Stubs/recipient_circle.php';

/** Exercises confirmed MCP calls with observable native state and notification doubles. */
final class DeckBoardCloneEffectsContractTest extends TestCase {
	private const TOOL = 'deck_clone_board';
	private const INPUT = ['board_id' => 7, 'with_cards' => true, 'with_assignments' => true, 'with_labels' => true, 'with_due_date' => true];
	private EffectsGate $gate;
	private bool $admitted = true;
	private bool $canRead = true;
	private bool $canCreate = true;
	private bool $protectCard = false;
	private bool $allowGroups = true;
	private bool $onlyOwnGroups = false;
	private bool $interrupt = false;
	private bool $skipLabels = false;
	private bool $readbackUnavailable = false;
	private array $groupUsers = ['carol'];
	private string $assignee = 'bob';
	private bool $extraCards = false;
	private bool $varyListOrder = false;
	private array $source = ['id' => 7, 'title' => "Project\u{202E} template", 'owner' => 'alice', 'color' => 'abcdef'];
	private array $acls = [
		['id' => 1, 'type' => 0, 'participant' => 'bob', 'permissionEdit' => true],
		['id' => 2, 'type' => 1, 'participant' => 'staff', 'permissionShare' => true],
	];
	private array $copies = [];
	private array $notices = [];
	private array $options = [];

	/** @return void Boot the real tool and capability gate around a native state fixture. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.19.4');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$apps->method('isEnabledForUser')->willReturn(true);
		$capability = new DeckCapabilities($apps, 35);
		$this->gate->serve(fn (): array => [$this->module($apps, $capability)],
			static fn (): CapabilityRegistry => new CapabilityRegistry([$capability], new NullLogger()));
	}

	/** @return void Freeze the plan, signed confirmation, ACL effects, Guests and denial without access. */
	public function testCloneFlow(): void {
		$flow = (new CriticalFlow('clone-board', self::TOOL, 'deck', 'create', self::INPUT,
			fn (): array => [$this->source, $this->acls, $this->copies, $this->notices, $this->options]))
			->changing(function (): void { $this->groupUsers[] = 'dana'; })
			->hiding(function (): void { $this->admitted = false; }, function (): void { $this->admitted = true; })
			->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $body->result->structuredContent->plan_state]);
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		self::assertSame([true, true, true, true, false, false], $this->options);
		self::assertSame(['bob', 'carol', 'dana'], $this->notices);
	}

	/** @return void A copy needs both grants, admin sharing approval and explicit confirmation. */
	public function testSharingGuardsAreRecheckedBeforeNativeCopy(): void {
		$plan = $this->preview();
		self::assertStringContainsString('Project� template* (#7)', $plan->content[0]->text);
		self::assertSame(2, $plan->structuredContent->card_count);
		self::assertSame(1, $plan->structuredContent->active_card_count);
		self::assertSame(1, $plan->structuredContent->archived_card_count);
		self::assertStringContainsString('card colors and start dates', $plan->content[0]->text);
		self::assertSame(['bob', 'carol'], array_column(array_filter($plan->structuredContent->people, fn (object $p) => $p->board_notice), 'id'));
		self::assertSame(['bob'], array_column(array_filter($plan->structuredContent->people, fn (object $p) => $p->assignment_notice), 'id'));
		$confirm = self::INPUT + ['confirm' => true, 'plan_state' => $plan->structuredContent->plan_state];
		self::assertTrue($this->gate->call(self::TOOL, $confirm)['body']->result->structuredContent->requiresConfirmation);
		$confirm['confirm_shared'] = true;
		$this->gate->grant('deck', 'share', false);
		self::assertSame('Unknown tool', $this->gate->call(self::TOOL, $confirm)['body']->error->message);
		$this->gate->grant('deck', 'share', true);
		$this->allowGroups = false;
		$denied = $this->gate->call(self::TOOL, $confirm)['body']->result;
		self::assertTrue($denied->isError);
		self::assertStringContainsString('Sharing with groups is turned off', $denied->content[0]->text);
		$this->allowGroups = true;
		$this->onlyOwnGroups = true;
		$denied = $this->gate->call(self::TOOL, $confirm)['body']->result;
		self::assertTrue($denied->isError);
		self::assertStringContainsString('one of your groups', $denied->content[0]->text);
		self::assertSame([], $this->copies);
		self::assertSame([], $this->notices);
	}

	/** @return void Card policy changes, native denials and external recipients prevent every native write. */
	public function testProtectedCardNativePolicyAndExternalAclStopCopy(): void {
		$confirm = $this->approval();
		$this->protectCard = true;
		$blocked = $this->gate->call(self::TOOL, $confirm)['body']->result;
		self::assertTrue($blocked->isError);
		self::assertStringNotContainsString('Hidden card', $blocked->content[0]->text);
		$this->protectCard = false;
		$this->acls[] = ['id' => 3, 'type' => Acl::PERMISSION_TYPE_REMOTE, 'participant' => 'hidden@remote.invalid'];
		$blocked = $this->gate->call(self::TOOL, $confirm)['body']->result;
		self::assertTrue($blocked->isError);
		self::assertStringContainsString('recipient from another server', $blocked->content[0]->text);
		self::assertStringNotContainsString('remote.invalid', $blocked->content[0]->text);
		array_pop($this->acls);
		$this->canRead = false;
		self::assertTrue($this->gate->call(self::TOOL, $confirm)['body']->result->isError);
		$this->canRead = true;
		$this->canCreate = false;
		self::assertTrue($this->gate->call(self::TOOL, $confirm)['body']->result->isError);
		self::assertSame([], $this->copies);
	}

	/** @return void A verified result needs both the native ID and matching cloned state. */
	public function testVerifiedCopyAndPartialResults(): void {
		$this->varyListOrder = true;
		$confirm = $this->approval();
		$success = $this->gate->call(self::TOOL, $confirm)['body']->result->structuredContent;
		self::assertTrue($success->confirmed);
		self::assertStringContainsString('Card colors and start dates are omitted', $success->message);
		self::assertSame(80, $success->board_id);
		$this->skipLabels = true;
		$mismatch = $this->gate->call(self::TOOL, $confirm)['body']->result->structuredContent;
		self::assertFalse($mismatch->confirmed);
		self::assertSame(81, $mismatch->board_id);
		self::assertFalse($mismatch->copy_checks->labels);
		self::assertTrue($mismatch->copy_checks->access);
		self::assertTrue($mismatch->copy_checks->lists);
		self::assertTrue($mismatch->copy_checks->cards);
		self::assertStringContainsString('Different or unverified: labels.', $mismatch->message);
		$this->interrupt = true;
		$partial = $this->gate->call(self::TOOL, $confirm)['body']->result->structuredContent;
		self::assertFalse($partial->confirmed);
		self::assertSame(82, $partial->possible_board_id);
		self::assertFalse($partial->copy_checks->access);
		self::assertSame([80, 81, 82], array_keys($this->copies));
	}

	/** @return void A policy failure during read-back preserves the native ID of an already created copy. */
	public function testAfterWritePolicyUnavailableKeepsCreatedId(): void {
		$confirm = $this->approval();
		$this->readbackUnavailable = true;
		$receipt = $this->gate->call(self::TOOL, $confirm)['body']->result->structuredContent;
		self::assertFalse($receipt->confirmed);
		self::assertSame(80, $receipt->board_id);
		self::assertArrayHasKey(80, $this->copies);
	}

	/** @return void Structural duplication does not consume protected cards, defaults without all optional fields. */
	public function testStructureOnlySkipsProtectedCardsAndNeedsSharedApprovalForAnotherOwner(): void {
		$this->protectCard = true;
		$this->source['owner'] = 'dana';
		$this->acls = [];
		$args = ['board_id' => 7, 'with_assignments' => true, 'with_labels' => true, 'with_due_date' => true];
		$plan = $this->gate->call(self::TOOL, $args)['body']->result->structuredContent;
		self::assertSame(0, $plan->card_count);
		self::assertTrue($plan->original_owner_loses_access);
		self::assertTrue($plan->requiresSharedConfirmation);
		$approval = $args + ['confirm' => true, 'plan_state' => $plan->plan_state];
		self::assertTrue($this->gate->call(self::TOOL, $approval)['body']->result->structuredContent->requiresConfirmation);
		self::assertTrue($this->gate->call(self::TOOL, $approval + ['confirm_shared' => true])['body']->result->structuredContent->confirmed);
		self::assertSame(array_fill(0, 6, false), $this->options);
	}

	/** @return void Copied teams count as access, with a single capped audience and no board notice for team-only accounts. */
	public function testTeamAndGroupAudience(): void {
		$this->source['owner'] = 'dana';
		$this->acls[] = ['id' => 3, 'type' => Acl::PERMISSION_TYPE_CIRCLE, 'participant' => 'team'];
		$plan = $this->preview()->structuredContent;
		$dana = array_column($plan->people, null, 'id')['dana'];
		self::assertFalse($dana->board_notice);
		self::assertFalse($plan->original_owner_loses_access);
		self::assertSame('team', $plan->access[2]->type);
		$this->groupUsers = array_map(static fn (int $id): string => 'member-' . $id, range(1, 30));
		$plan = $this->preview();
		self::assertCount(25, $plan->structuredContent->people);
		self::assertSame(32, $plan->structuredContent->people_count);
		self::assertStringContainsString('Showing 25 of 32 people', $plan->content[0]->text);
		self::assertObjectNotHasProperty('accounts', $plan->structuredContent->access[1]);
	}

	/** @return void Authorization and volume failures are actionable before writing. */
	public function testAssignmentAndVolumeRefusals(): void {
		foreach (['dana' => 'would lack access', 'disabled' => 'is disabled'] as $uid => $message) {
			$this->assignee = $uid;
			$text = $this->preview()->content[0]->text;
			self::assertStringContainsString(ucfirst($uid), $text);
			self::assertStringContainsString('First', $text);
			self::assertStringContainsString($message, $text);
			self::assertStringContainsString('with_assignments: false', $text);
		}
		$this->extraCards = true;
		self::assertStringContainsString('at most 500 cards', $this->preview()->content[0]->text);
		self::assertSame([], $this->copies);
	}

	/** @return object Protocol preview of the full card copy. */
	private function preview(): object {
		return $this->gate->call(self::TOOL, self::INPUT)['body']->result;
	}

	/** @return array<string,mixed> Current confirmation of a full board copy. */
	private function approval(): array {
		return self::INPUT + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $this->preview()->structuredContent->plan_state];
	}

	/** @param IAppManager $apps Optional Deck app. @param DeckCapabilities $capability Native capability.
	 * @return DeckModule Production tool wired to observable native stubs. */
	private function module(IAppManager $apps, DeckCapabilities $capability): DeckModule {
		$directory = $this->createStub(IUserManager::class);
		$directory->method('get')->willReturnCallback($this->user(...));
		$group = $this->createStub(IGroup::class);
		$group->method('count')->willReturn(count($this->groupUsers));
		$group->method('getUsers')->willReturn(array_map($this->user(...), $this->groupUsers));
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('get')->willReturnMap([['staff', $group]]);
		$server = $this->createStub(IManager::class);
		$server->method('shareApiEnabled')->willReturn(true);
		$server->method('allowGroupSharing')->willReturn($this->allowGroups);
		$server->method('shareWithGroupMembersOnly')->willReturn($this->onlyOwnGroups);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([...$this->native(), [IUserManager::class, $directory], [\OCA\Deck\Service\CirclesService::class, new BoardCloneTestTeam()]]);
		$services = new DeckServiceContext($container);
		$exclusions = $this->createStub(CollectionExclusions::class);
		$protections = $this->createStub(CardProtections::class);
		$config = $this->createStub(IAppConfig::class);
		$config->method('hasKey')->willReturn($this->protectCard);
		$config->method('getValueString')->willReturn('{"v":1,"personal":[],"administrative":[{"ruleId":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","cardId":"71","createdAt":1800000000}]}');
		$protections->method('snapshot')->willReturn(CardProtectionSnapshot::fromConfig(new CardRuleConfig($config)));
		$admission = $this->createStub(DeckObjectScope::class);
		$admission->method('allows')->willReturnCallback(function (string $actor, string $type, string $id): bool {
			if ($this->readbackUnavailable && $id !== '7') {
				throw new PolicyUnavailable('Fixture policy unavailable during read-back');
			}
			return $this->admitted;
		});
		$boards = new DeckMemberBoard($services, $admission);
		$scope = new BoardScope($this->gate->policy(), $exclusions, $protections);
		$language = $this->createStub(IL10N::class);
		$language->method('t')->willReturnCallback(static fn (string $message): string => $message);
		$languages = $this->createStub(IFactory::class);
		$languages->method('get')->willReturn($language);
		$native = new DeckBoardClone($services, $languages);
		$contents = new BoardCloneContents($services);
		$members = new DeckMemberEffects($services, $directory, $groups, $apps, new ShareAudienceRules($server, $directory, $groups));
		$planner = new BoardClonePreview($scope, $boards, $native, $contents, new BoardCloneAudience($members, $services),
			new PlanState($this->gate->config()));
		$writer = new BoardCloneHandler($planner, $native, new BoardCloneReceipt($boards, $native, $contents), new NullLogger());
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturnMap([[CloneBoard::class, new CloneBoard($writer, $planner)]]);
		return new DeckModule($tools, new DeckGuideNotes($capability));
	}

	/** @return list<array{class-string,object}> Native services backed by the test's source and new boards. */
	private function native(): array {
		$boards = $this->createStub(BoardMapper::class);
		$boards->method('find')->willReturnCallback(fn (int $id): Board => new Board($id === 7 ? $this->source : $this->copies[$id]));
		$boards->method('findAllByOwner')->willReturnCallback(fn (): array => array_map(static fn (array $row): Board => new Board($row), $this->copies));
		$acls = $this->createStub(AclMapper::class);
		$acls->method('findAll')->willReturnCallback(fn (int $id): array => array_map(static fn (array $acl): Acl => new Acl($acl),
			$id === 7 ? $this->acls : $this->copies[$id]['acls']));
		$lists = $this->createStub(StackMapper::class);
		$lists->method('findAll')->willReturnCallback(function (int $board): array {
			$rows = [new Stack(['id' => $board * 10, 'title' => 'Inbox', 'order' => 0])];
			if ($this->varyListOrder) {
				$rows[] = new Stack(['id' => $board * 10 + 1, 'title' => 'Later', 'order' => 0]);
			}
			return $board === 7 ? $rows : array_reverse($rows);
		});
		$labels = $this->createStub(LabelMapper::class);
		$label = new Label(['id' => 5, 'title' => 'Plan', 'color' => 'aabbcc']);
		$labels->method('findAll')->willReturnCallback(fn (int $id): array => $id === 7 || !$this->skipLabels ? [$label] : []);
		$labels->method('findAssignedLabelsForCard')->willReturnCallback(fn (int $id): array =>
			$id === 70 || ($id % 10 === 0 && $this->options[2]) ? [$label] : []);
		$assignments = $this->createStub(AssignmentMapper::class);
		$assignments->method('findAll')->willReturnCallback(fn (int $id): array =>
			$id === 70 || ($id % 10 === 0 && $this->options[1]) ? [new Assignment(['participant' => $this->assignee])] : []);
		$cards = $this->createStub(CardMapper::class);
		$cards->method('findAllForStacks')->willReturnCallback(fn (array $ids): array => $this->cards($ids[0], false));
		$cards->method('findAllArchivedForStacks')->willReturnCallback(fn (array $ids): array => $this->cards($ids[0], true));
		$permission = $this->createStub(PermissionService::class);
		$permission->method('checkPermission')->willReturn($this->canRead);
		$permission->method('canCreate')->willReturn($this->canCreate);
		$service = $this->createStub(BoardService::class);
		$service->method('clone')->willReturnCallback($this->clone(...));
		return [[BoardMapper::class, $boards], [AclMapper::class, $acls], [StackMapper::class, $lists], [LabelMapper::class, $labels],
			[CardMapper::class, $cards], [AssignmentMapper::class, $assignments], [PermissionService::class, $permission], [BoardService::class, $service]];
	}

	/** @param int $id Source board. @param string $actor New owner. @param bool ...$options Exact native flags.
	 * @return Board Copy or native exception after a partial insert. */
	private function clone(int $id, string $actor, bool ...$options): Board {
		self::assertSame(7, $id);
		$newId = 80 + count($this->copies);
		$this->options = $options;
		$acls = $this->interrupt ? [] : $this->acls;
		$this->copies[$newId] = ['id' => $newId, 'title' => $this->source['title'] . ' (copy)',
			'owner' => $actor, 'color' => $this->source['color'], 'acls' => $acls, 'options' => $options];
		if ($this->interrupt) {
			throw new \RuntimeException('Native clone interrupted after creating the board');
		}
		foreach ($acls as $row) {
			array_push($this->notices, ...($row['type'] === 0 ? [$row['participant']] : $this->groupUsers));
		}
		return new Board($this->copies[$newId]);
	}

	/** @param int $stack Native list. @param bool $archived Card archive predicate. @return array<int,list<Card>> Cards by list. */
	private function cards(int $stack, bool $archived): array {
		$options = $stack === 70 ? [true, true, true, true] : $this->copies[intdiv($stack, 10)]['options'];
		if (!$options[0]) {
			return [];
		}
		if ($this->extraCards && !$archived) { return [$stack => array_fill(0, 500, new Card())]; }
		return [$stack => [new Card(['id' => $stack + (int)$archived, 'title' => $archived ? 'Hidden card' : 'First',
			'archived' => $archived, 'owner' => 'alice', 'duedate' => $options[3] ? new \DateTime('2027-03-01T12:00:00Z') : null])]];
	}

	/** @param string $uid Exact native account. @return IUser Existing local account. */
	private function user(string $uid): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($uid !== 'disabled');
		$user->method('getDisplayName')->willReturn(ucfirst($uid));
		return $user;
	}
}

/** Native team service, circle and inherited member fixture. */
final class BoardCloneTestTeam {
	public function isCirclesEnabled(): bool { return true; }
	public function getCircle(string $id): self { return $this; }
	public function getDisplayName(): string { return 'Team'; }
	public function isLocal(): bool { return true; }
	public function getInheritedMembers(bool $detailed): array { return [$this]; }
	public function getLevel(): int { return \OCA\Circles\Model\Member::LEVEL_MEMBER; }
	public function getUserId(): string { return 'dana'; }
	public function getUserType(): int { return \OCA\Circles\Model\Member::TYPE_USER; }
}
