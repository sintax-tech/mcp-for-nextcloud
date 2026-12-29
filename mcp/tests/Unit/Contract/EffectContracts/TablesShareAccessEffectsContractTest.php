<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Confirmation\PlanState;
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

	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$app = $this->createStub(IAppManager::class);
		$app->method('getAppVersion')->willReturn('2.5.0');
		$app->method('isEnabledForAnyone')->willReturn(true);
		$capability = new Native\TablesWriteCapabilities($app, new NullLogger(), 35, static fn (): bool => true);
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
		self::assertFalse($reader['publicLink']);
		$reply = $this->gate->call('tables_update_share', self::REQUEST)['body']->result;
		self::assertTrue($reply->isError);
		self::assertSame([], $this->writes);
	}

	/** @return void Increasing rights asks for explicit shared approval; verified postwrite failure uses the recorded response. */
	public function testReadbackFailureIsUnverified(): void {
		$plan = $this->gate->call('tables_update_share', self::REQUEST)['body']->result->structuredContent;
		self::assertSame('Operations', $plan->target->title);
		$args = self::REQUEST + ['confirm' => true, 'plan_state' => $plan->plan_state];
		self::assertTrue($this->jsonAnswer('tables_update_share', $args)['requiresConfirmation']);
		self::assertSame([], $this->writes);
		$this->loseReadback = true;
		$receipt = $this->jsonAnswer('tables_update_share', $args + ['confirm_shared' => true]);
		$recorded = json_decode((string)file_get_contents(__DIR__ . '/../../Mcp/Activity/incomplete-answers.json'), true);
		self::assertSame($recorded['tables_update_share']['receipt'], $receipt);
		self::assertSame([[7, ['update' => true]]], $this->writes);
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
		$refs = new TableReferences(new TableScope($this->gate->policy()), $this->createStub(TableParents::class));
		$access = new Native\NodeShareAccess($services, new Native\SchemaTargetReader($services), $refs, new Native\NodeAudience($services));
		$flow = new SchemaFlow(new Native\SchemaGateway(), new PlanState($this->gate->config()), $this->gate->policy(),
			$this->createStub(TablesSessionGuard::class), $capability, new CapabilityRegistry([$capability], new NullLogger()));
		$action = new Native\UpdateShareAction($access, $services, $this->createStub(Native\SchemaSharePolicy::class));
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([[ListShares::class, new ListShares(new ListSharesHandler($access))],
			[UpdateShare::class, new UpdateShare(new UpdateShareHandler($flow, $action), new UpdateSharePreview($flow, $action))]]);
		return new TablesModule($container);
	}

	/** @param string $name Request-bound service key. @return object Native fixture service. */
	private function service(string $name): object {
		return match ($name) {
			'contexts' => $this->double($name, ['findAll' => fn (): array => [$this->double('portal', [
				'getId' => static fn (): int => 11, 'getName' => static fn (): string => 'Portal',
				'getNodes' => static fn (): array => [['node_type' => 0, 'node_id' => 21]],
			])]]),
			'tableMapper' => $this->double($name, ['find' => fn (): object => $this->double('table', [
				'getId' => static fn (): int => 21, 'getTitle' => static fn (): string => 'Operations',
				'jsonSerialize' => static fn (): array => ['id' => 21],
				'isFederated' => static fn (): bool => false,
			])]),
			'permissions' => $this->double($name, ['canReadColumnsByTableId' => static fn (): bool => true,
				'canManageTableById' => fn (): bool => $this->manager,
				'canReadShare' => fn (object $share): bool => $this->manager || $share->getId() === 7]),
			'shares' => $this->double($name, ['find' => fn (int $id): object => $this->readback
				? $this->share($id, 'user') : throw new \RuntimeException('readback failed'),
				'findAll' => fn (): array => [$this->share(7, 'user'), $this->share(8, 'circle'), $this->share(9, 'link')],
				'updatePermission' => function (int $id, array $patch): object {
					$this->writes[] = [$id, $patch];
					$this->bits = array_replace($this->bits, $patch);
					$this->readback = !$this->loseReadback;
					return $this->share($id, 'user');
				}]),
		};
	}

	/** @param int $id Fixture ID. @param string $kind Share discriminator. @return object Synthetic native share. */
	private function share(int $id, string $kind): object {
		$methods = ['getId' => static fn (): int => $id,
			'getNodeType' => static fn (): string => 'table', 'getNodeId' => static fn (): int => 21,
			'getReceiverType' => static fn (): string => $kind, 'getReceiver' => static fn (): string => $kind === 'link' ? 'private-link' : 'bob',
			'getReceiverDisplayName' => static fn (): string => 'Bob', 'getLastEditAt' => static fn (): string => '2026-12-01 10:00:00'];
		foreach ($this->bits as $key => $value) $methods['getPermission' . ucfirst($key)] = static fn (): bool => $value;
		return $this->double('share', $methods);
	}

	/** @param string $name Fixture object name. @param array<string,callable> $methods Native fixture methods. @return TablesDouble Strict fixture. */
	private function double(string $name, array $methods): TablesDouble {
		return new TablesDouble($name, $methods, new \ArrayObject());
	}
}
