<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\NodeShareText;
use OCP\{IGroup, IGroupManager, IUser, IUserManager};
use OCP\Share\IManager;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences, TableScope};
use OCA\Mcp\Modules\Tables\Integration as Native;
use OCA\Mcp\Modules\Tables\Reading\ListSharesHandler;
use OCA\Mcp\Modules\Tables\Sharing\{UpdateShareHandler, UpdateSharePreview};
use OCA\Mcp\Modules\Tables\TablesModule;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\Tools\{ListShares, UpdateShare};
use OCA\Mcp\Modules\Tables\Writing\SchemaFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesDouble;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** Tables share plans, filters and native effects through the normal registry. */
final class TablesShareAccessEffectsContractTest extends TestCase {
	private const NODE = ['node_type' => 'table', 'node_id' => 21];
	private const REQUEST = self::NODE + ['share_id' => 7, 'patch' => ['update' => true]];
	private array $bits = ['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false];
	private array $writes = [];
	private EffectsGate $gate;
	private bool $manager = true;
	private bool $readback = true;
	private bool $loseReadback = false;
	private bool $readable = true;
	private bool $owned = true;
	private string $otherOwner = 'other';
	private bool $inGroup = false;
	private bool $allowedRecipient = true;
	private bool $sharingDisabled = false;
	private bool $nativeUpdate = true;
	private ?array $scope = null;
	private int $boundNode = 21;
	private string $kind = 'user';
	private string $recipient = 'bob';
	private string $name = 'Bob';
	private string $title = 'Operations';
	private string $revision = '2026-12-01 10:00:00';
	private UpdateSharePreview $preview;

	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$app = $this->createStub(IAppManager::class);
		$app->method('getAppVersion')->willReturn('2.5.0');
		$app->method('isEnabledForAnyone')->willReturn(true);
		$capability = new Native\TablesWriteCapabilities($app, new NullLogger(), 35, fn (array $member): bool => $this->nativeUpdate || $member[1] !== 'updatePermission');
		$this->gate->serve(fn (): array => [$this->module($capability)], static fn (): CapabilityRegistry =>
			new CapabilityRegistry([$capability], new NullLogger()));
	}

	/** @return void Only the single permission bit is written, under the same share identity. */
	public function testUpdateShareTranscript(): void {
		$flow = (new CriticalFlow('update-share', 'tables_update_share', 'tables', 'share', self::REQUEST,
			fn (): array => ['bits' => $this->bits, 'writes' => $this->writes]))
			->changing(function (): void { $this->bits['create'] = true; })
			->withoutVisibility('Tables shares are scoped to the node and do not refer to Files tags.')
			->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $body->result->structuredContent->plan_state]);
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);
		self::assertSame([[7, ['update' => true]]], $this->writes);
		self::assertTrue($this->bits['read'] && $this->bits['create'] && $this->bits['update']);
	}

	/** @return void A reader sees only native-visible shares. Link tokens and passwords are absent even for a manager. */
	public function testListIsFilteredAndRedacted(): void {
		$this->gate->grant('tables', 'read', false);
		$manager = $this->jsonAnswer('tables_list_shares', self::NODE);
		self::assertTrue($manager['publicLink']);
		self::assertSame([7, 8], array_column($manager['shares'], 'id'));
		self::assertSame([11], array_column($manager['applications'], 'id'));
		self::assertStringNotContainsString('private-link', json_encode($manager));
		$this->manager = false;
		$reader = $this->jsonAnswer('tables_list_shares', self::NODE);
		self::assertSame([7], array_column($reader['shares'], 'id'));
		self::assertNull($reader['publicLink']);
		$reply = $this->gate->call('tables_update_share', self::REQUEST)['body']->result;
		self::assertTrue($reply->isError);
		self::assertSame([], $this->writes);
	}

	/** @return void Increasing rights asks for explicit shared approval; verified postwrite failure uses the recorded response. */
	public function testReadbackFailureIsUnverified(): void {
		$plan = $this->gate->call('tables_update_share', self::REQUEST)['body']->result->structuredContent;
		self::assertSame('Operations', $plan->target->title);
		$args = self::REQUEST + ['confirm' => true, 'plan_state' => $plan->plan_state];
		$repeat = $this->jsonAnswer('tables_update_share', $args);
		self::assertTrue($repeat['requiresConfirmation']);
		self::assertSame(NodeShareText::increaseNotice(), $repeat['message']);
		self::assertSame([], $this->writes);
		$this->loseReadback = true;
		$receipt = $this->jsonAnswer('tables_update_share', $args + ['confirm_shared' => true]);
		$recorded = json_decode((string)file_get_contents(__DIR__ . '/../../Mcp/Activity/incomplete-answers.json'), true);
		self::assertSame($recorded['tables_update_share']['receipt'], $receipt);
		self::assertSame([[7, ['update' => true]]], $this->writes);
	}

	/** @return void Stored flags and effective permissions describe the same share separately. */
	public function testReportNativePermissionImplications(): void {
		$this->bits['update'] = true;
		$args = self::NODE + ['share_id' => 7, 'patch' => ['read' => false]];
		$plan = $this->plan($args);
		self::assertFalse($plan->after->permissions->read);
		self::assertTrue($plan->after->effectivePermissions->read);
		$receipt = $this->confirm($args, $plan);
		self::assertSame('observed', $receipt['status']);
		self::assertTrue($receipt['observed']['effectivePermissions']['read']);

		$plan = $this->plan(self::NODE + ['share_id' => 7, 'patch' => ['manage' => true]]);
		self::assertSame(array_fill_keys(NodeShareText::PERMISSIONS, true), (array)$plan->after->effectivePermissions);
		self::assertSame([NodeShareText::manageNotice(), NodeShareText::effectiveNotice()], $plan->notes);
	}

	/** @return void A delegated manager cannot reduce someone else's access without shared confirmation. */
	public function testReductionOnAnotherOwnersTableNeedsSharedConfirmation(): void {
		$this->owned = false;
		$args = self::NODE + ['share_id' => 7, 'patch' => ['read' => false]];
		$plan = $this->plan($args);
		self::assertTrue($plan->shared);
		$repeat = $this->confirm($args, $plan);
		self::assertTrue($repeat['requiresConfirmation']);
		self::assertSame(\OCA\Mcp\Modules\Tables\Presentation\SchemaMessages::shared(), $repeat['message']);
		self::assertSame([], $this->writes);
		self::assertSame('observed', $this->confirm($args, $plan, true)['status']);
	}

	/** @return void Revoking one's own management has a warning and an authorized readback without requiring management again. */
	public function testReduceOwnManagementWhileSharingIsDisabled(): void {
		$this->owned = false;
		$this->recipient = EffectsGate::USER;
		$this->bits['manage'] = true;
		$this->sharingDisabled = true;
		$this->assertRefused('tables_update_share', self::NODE + ['share_id' => 7, 'patch' => ['read' => false]]);
		$args = self::NODE + ['share_id' => 7, 'patch' => ['manage' => false]];
		$plan = $this->plan($args);
		self::assertContains(NodeShareText::selfReduction(), $plan->notes);
		$receipt = $this->confirm($args, $plan, true);
		self::assertSame('observed', $receipt['status']);
		self::assertFalse($receipt['observed']['permissions']['manage']);
	}

	/** @return void A manager losing access through a group gets the warning and can read back that share. */
	public function testGroupSelfReductionUsesGroupDisplayNameAndCanReadBack(): void {
		$this->owned = false;
		$this->kind = 'group';
		$this->recipient = 'operators';
		$this->name = "Night\u{202E} Shift";
		$this->inGroup = true;
		$this->bits['manage'] = true;
		$args = self::NODE + ['share_id' => 7, 'patch' => ['manage' => false]];
		$plan = $this->plan($args);
		self::assertSame('operators', $plan->before->recipient->id);
		self::assertSame("Night\u{FFFD} Shift", $plan->before->recipientName);
		self::assertContains(NodeShareText::selfReduction(), $plan->notes);
		self::assertSame('observed', $this->confirm($args, $plan, true)['status']);
	}

	/** @return void The application warning applies to another manager without implying self-removal. */
	public function testRemovalOfAnotherRecipientsManagementWarnsAboutApplications(): void {
		$this->bits['manage'] = true;
		$plan = $this->plan(self::NODE + ['share_id' => 7, 'patch' => ['manage' => false]]);
		self::assertContains(NodeShareText::applicationsKeepAccess(), $plan->notes);
		self::assertNotContains(NodeShareText::selfReduction(), $plan->notes);
	}

	/** @return void Delete implies read independently of manage, update and the stored read flag. */
	public function testDeleteAloneImpliesRead(): void {
		$this->bits['read'] = false;
		$plan = $this->plan(self::NODE + ['share_id' => 7, 'patch' => ['delete' => true]]);
		self::assertFalse($plan->after->permissions->read);
		self::assertTrue($plan->after->effectivePermissions->read);
	}

	/** @return void Changing between two other owners invalidates a prior shared plan. */
	public function testApprovalBindsTheExactOtherOwner(): void {
		$this->owned = false;
		$before = $this->plan(self::REQUEST);
		$this->otherOwner = 'different-other-owner';
		$after = $this->plan(self::REQUEST);
		self::assertTrue($before->shared);
		self::assertTrue($after->shared);
		self::assertNotSame($before->plan_state, $after->plan_state);
	}

	/** @return void Scope and native node readability are independent of native share visibility. */
	public function testListingRequiresScopeAndNativeRead(): void {
		$this->scope = ['42'];
		$this->assertRefused('tables_list_shares', self::NODE);
		$this->scope = ['21'];
		$this->readable = false;
		$this->assertRefused('tables_list_shares', self::NODE);
	}

	/** @return void A share on an excluded table cannot pass via an admitted node ID. */
	public function testShareMustBelongToTheAdmittedNodeAndHaveALocalRecipient(): void {
		$this->scope = ['21'];
		$this->boundNode = 42;
		$this->assertRefused('tables_update_share', self::REQUEST);
		$list = $this->jsonAnswer('tables_list_shares', self::NODE);
		self::assertSame([8], array_column($list['shares'], 'id'));
		$this->boundNode = 21;
		$this->kind = 'circle';
		$this->assertRefused('tables_update_share', self::NODE + ['share_id' => 7, 'patch' => ['read' => false]]);
	}

	/** @return void Policy checks increases and hostile directory labels are marked across the display boundary. */
	public function testRecipientPolicyAndVisibleName(): void {
		$this->allowedRecipient = false;
		$this->assertRefused('tables_update_share', self::REQUEST);
		$this->allowedRecipient = true;
		$this->name = "B\u{202E}ob";
		$plan = $this->plan(self::REQUEST);
		self::assertSame('bob', $plan->before->recipient->id);
		self::assertSame("B\u{FFFD}ob", $plan->before->recipientName);
		$list = $this->jsonAnswer('tables_list_shares', self::NODE);
		self::assertSame("B\u{FFFD}ob", $list['shares'][0]['recipientName']);
		self::assertSame([11], array_column($list['applications'], 'id'));
	}

	/** @return void A change just to the revision or target metadata invalidates an approved plan. */
	public function testApprovalBindsRevisionAndTargetSeparately(): void {
		$plan = $this->plan(self::REQUEST);
		$this->revision = '2026-12-01 10:00:01';
		$revised = $this->plan(self::REQUEST);
		self::assertNotSame($plan->plan_state, $revised->plan_state);
		$this->title = 'Renamed';
		$renamed = $this->plan(self::REQUEST);
		self::assertNotSame($revised->plan_state, $renamed->plan_state);
		$stale = self::REQUEST + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $revised->plan_state];
		$result = $this->gate->call('tables_update_share', $stale)['body']->result;
		self::assertSame($renamed->plan_state, $result->structuredContent->plan_state);
		self::assertSame([], $this->writes);
	}

	/** @return void Even directly entering the planner requires the update-specific capability. */
	public function testSharePreviewRequiresItsOwnCapability(): void {
		$this->nativeUpdate = false;
		$this->jsonAnswer('tables_list_shares', self::NODE);
		$this->expectException(ToolFailure::class);
		$this->preview->preview(self::REQUEST, EffectsGate::USER);
	}

	/** @param array<string,mixed> $args Request. @return object Authorized plan. */
	private function plan(array $args): object {
		$result = $this->gate->call('tables_update_share', $args)['body']->result;
		self::assertFalse($result->isError ?? false, json_encode($result));
		return $result->structuredContent;
	}

	/** @param array<string,mixed> $args Request. @param object $plan Approved plan. @param bool $shared Shared approval. @return array Confirm response. */
	private function confirm(array $args, object $plan, bool $shared = false): array {
		return $this->jsonAnswer('tables_update_share', $args + ['confirm' => true, 'confirm_shared' => $shared, 'plan_state' => $plan->plan_state]);
	}

	/** @param string $tool Tool. @param array<string,mixed> $args Request. @return void */
	private function assertRefused(string $tool, array $args): void {
		self::assertTrue($this->gate->call($tool, $args)['body']->result->isError);
		self::assertSame([], $this->writes);
	}

	/** @param string $tool Tool name. @param array<string,mixed> $args Request. @return array<string,mixed> Tool JSON. */
	private function jsonAnswer(string $tool, array $args): array {
		$result = $this->gate->call($tool, $args)['body']->result;
		return json_decode($result->content[0]->text, true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param Native\TablesWriteCapabilities $capability Pinned profile double. @return TablesModule Real handlers. */
	private function module(Native\TablesWriteCapabilities $capability): TablesModule {
		$services = $this->createStub(Native\SchemaServices::class);
		$services->method('version')->willReturn('2.5.0');
		$services->method('get')->willReturnCallback(fn (string $name): object => $this->service($name));
		$services->method('nodeType')->willReturn(0);
		$scopePolicy = $this->createStub(GrantPolicy::class);
		$scopePolicy->method('scopeItems')->willReturnCallback(fn (): ?array => $this->scope);
		$refs = new TableReferences(new TableScope($scopePolicy), $this->createStub(TableParents::class));
		$access = new Native\NodeShareAccess($services, new Native\SchemaTargetReader($services), $refs, new Native\NodeAudience($services));
		$flow = new SchemaFlow(new Native\SchemaGateway(), new PlanState($this->gate->config()), $this->gate->policy(),
			$this->createStub(TablesSessionGuard::class), $capability, new CapabilityRegistry([$capability], new NullLogger()));
		$manager = $this->createStub(IManager::class);
		$manager->method('sharingDisabledForUser')->willReturnCallback(fn (): bool => $this->sharingDisabled);
		$users = $this->createStub(IUserManager::class);
		$users->method('userExists')->willReturnCallback(fn (): bool => $this->allowedRecipient);
		$user = $this->createStub(IUser::class);
		$user->method('getDisplayName')->willReturnCallback(fn (): string => $this->name);
		$users->method('get')->willReturn($user);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(fn (string $uid, string $gid): bool => $uid === EffectsGate::USER && $gid === $this->recipient && $this->inGroup);
		$group = $this->createStub(IGroup::class);
		$group->method('getDisplayName')->willReturnCallback(fn (): string => $this->name);
		$groups->method('get')->willReturn($group);
		$action = new Native\UpdateShareAction($access, $services, new Native\SchemaSharePolicy($manager, $users, $groups));
		$this->preview = new UpdateSharePreview($flow, $action);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([[ListShares::class, new ListShares(new ListSharesHandler($access))],
			[UpdateShare::class, new UpdateShare(new UpdateShareHandler($flow, $action), $this->preview)]]);
		return new TablesModule($container);
	}

	/** @param string $name Request-bound service key. @return object Native fixture service. */
	private function service(string $name): object {
		return match ($name) {
			'contexts' => $this->double($name, ['findAll' => fn (): array => [$this->double('portal', [
				'getId' => static fn (): int => 11, 'getName' => static fn (): string => 'Portal',
				'getNodes' => static fn (): array => [['node_type' => 0, 'node_id' => 21]],
			]), $this->double('other portal', ['getId' => static fn (): int => 12, 'getName' => static fn (): string => 'Another',
				'getNodes' => static fn (): array => [['node_type' => 1, 'node_id' => 21], ['node_type' => 0, 'node_id' => 42]]])]]),
			'tableMapper' => $this->double($name, ['find' => fn (): object => $this->double('table', [
				'getId' => static fn (): int => 21, 'getTitle' => fn (): string => $this->title,
				'getOwnership' => fn (): string => $this->owned ? EffectsGate::USER : $this->otherOwner,
				'jsonSerialize' => static fn (): array => ['id' => 21],
				'isFederated' => static fn (): bool => false,
			])]),
			'permissions' => $this->double($name, ['canReadColumnsByTableId' => fn (): bool => $this->readable,
				'canManageElementById' => fn (): bool => $this->manager,
				'canManageTableById' => fn (): bool => $this->manager,
				'canReadShare' => fn (object $share): bool => $this->manager || $share->getId() === 7]),
			'shares' => $this->double($name, ['find' => fn (int $id): object => $this->readback
				? $this->share($id, $this->kind) : throw new \RuntimeException('readback failed'),
				'findAll' => fn (): array => [$this->share(7, $this->kind), $this->share(8, 'circle'), $this->share(9, 'link')],
				'updatePermission' => function (int $id, array $patch): object {
					$this->writes[] = [$id, $patch];
					$this->bits = array_replace($this->bits, $patch);
					$this->readback = !$this->loseReadback;
					$self = $this->kind === 'user' ? $this->recipient === EffectsGate::USER : $this->inGroup;
					if ($self && ($patch['manage'] ?? null) === false) $this->manager = false;
					return $this->share($id, $this->kind);
				}]),
		};
	}

	/** @param int $id Fixture ID. @param string $kind Share discriminator. @return object Synthetic native share. */
	private function share(int $id, string $kind): object {
		$methods = ['getId' => static fn (): int => $id,
			'getNodeType' => static fn (): string => 'table', 'getNodeId' => fn (): int => $id === 7 ? $this->boundNode : 21,
			'getReceiverType' => static fn (): string => $kind, 'getReceiver' => fn (): string => $kind === 'link' ? 'private-link' : $this->recipient,
			'getReceiverDisplayName' => fn (): string => $this->name, 'getLastEditAt' => fn (): string => $this->revision];
		foreach ($this->bits as $key => $value) $methods['getPermission' . ucfirst($key)] = static fn (): bool => $value;
		return $this->double('share', $methods);
	}

	/** @param string $name Fixture object name. @param array<string,callable> $methods Native fixture methods. @return TablesDouble Strict fixture. */
	private function double(string $name, array $methods): TablesDouble {
		return new TablesDouble($name, $methods, new \ArrayObject());
	}
}
