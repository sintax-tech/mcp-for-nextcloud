<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Tables\Checking\{TableScope, TableScopeRefusal};
use OCA\Mcp\Modules\Tables\Integration\{SchemaGateway, ScopedSchemaGateway, TablesWriteCapabilities};
use OCA\Mcp\Modules\Tables\Writing\SchemaFlow;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Every schema/share tool revalidates scope between preview and confirm, preserving native-attempt uncertainty. */
final class SchemaScopeProtocolTest extends TestCase {
	/** @return array<string,array{string,array<string,mixed>}> Every published schema/share action. */
	public static function actions(): array {
		$cases = [
			'create_table' => ['title' => 'New'],
			'update_table' => ['table_id' => 1, 'patch' => ['title' => 'New']],
			'create_column' => ['table_id' => 1, 'title' => 'New', 'type' => 'text', 'subtype' => 'line'],
			'update_column' => ['table_id' => 1, 'column_id' => 11, 'patch' => ['title' => 'New']],
			'create_view' => ['table_id' => 1, 'title' => 'New'],
			'update_view' => ['table_id' => 1, 'view_id' => 21, 'patch' => ['title' => 'New']],
			'share_node' => ['node_type' => 'table', 'node_id' => 1, 'recipient' => ['type' => 'user', 'id' => 'bob'], 'permissions' => ['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false]],
			'unshare_node' => ['node_type' => 'view', 'node_id' => 21, 'share_id' => 3],
		];
		return array_map(static fn (string $name, array $args): array => [$name, $args], array_keys($cases), array_values($cases));
	}

	#[DataProvider('actions')]
	public function testRevokedScopeAfterPreviewPreventsEveryNativeEffect(string $name, array $args): void {
		$items = null;
		$inner = $this->createMock(SchemaGateway::class);
		$inner->expects($this->once())->method('prepare')->willReturnCallback(static fn ($action, array $arguments): array => [
			'arguments' => $arguments, 'version' => '2.3.2', 'profile' => '2.3.2', 'before' => [], 'after' => ['title' => 'New'], 'shared' => false, 'noop' => false,
		]);
		$inner->expects($this->never())->method('apply');
		$inner->expects($this->never())->method('observe');
		$flow = $this->flow($items, $inner);
		$action = SchemaActionFixture::of($this, $name);
		$plan = $flow->preview($action, $args, 'alice');
		$items = [];
		$this->expectException(TableScopeRefusal::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		$flow->handle($action, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
	}

	#[DataProvider('actions')]
	public function testUnreadablePreviewAndConfirmStayUnavailableBeforeNativeLookup(string $name, array $args): void {
		foreach ([false, true] as $confirm) {
			$items = new PolicyUnavailable('Resource scope unavailable');
			$inner = $this->createMock(SchemaGateway::class);
			$inner->expects($this->never())->method('prepare');
			$inner->expects($this->never())->method('apply');
			$flow = $this->flow($items, $inner);
			try {
				$flow->handle(SchemaActionFixture::of($this, $name), $args + ['confirm' => $confirm, 'plan_state' => 'unused'], 'alice');
				$this->fail('Unreadable scope admitted');
			} catch (PolicyUnavailable $e) { $this->assertSame('Resource scope unavailable', $e->getMessage()); }
		}
	}

	public function testAnExceptionFromTheNativeAttemptRemainsUncertainAndIsObserved(): void {
		$items = null;
		$inner = $this->createMock(SchemaGateway::class);
		$inner->method('prepare')->willReturnCallback(static fn ($action, array $arguments): array => [
			'arguments' => $arguments, 'version' => '2.3.2', 'profile' => '2.3.2', 'before' => [], 'after' => ['title' => 'New'], 'shared' => false, 'noop' => false,
		]);
		$inner->expects($this->once())->method('apply')->willThrowException(new PolicyUnavailable('listener failed after the effect'));
		$inner->expects($this->once())->method('observe')->willReturn(['title' => 'New']);
		$flow = $this->flow($items, $inner);
		$action = SchemaActionFixture::of($this, 'update_table');
		$args = ['table_id' => 1, 'patch' => ['title' => 'New']];
		$plan = $flow->preview($action, $args, 'alice');
		$result = $flow->handle($action, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertTrue($receipt['attemptFailed']);
		$this->assertSame('observed', $receipt['status']);
	}

	/** @param list<string>|null|\Throwable $items Mutable between independent calls. @param SchemaGateway $inner Native boundary. @return SchemaFlow Real confirmation protocol over the scope decorator. */
	private function flow(array|null|\Throwable &$items, SchemaGateway $inner): SchemaFlow {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn(true);
		$policy->method('scopeItems')->with('alice', 'tables')->willReturnCallback(static function () use (&$items): ?array {
			if ($items instanceof \Throwable) throw $items;
			return $items;
		});
		$scope = new TableScope($policy);
		$gateway = new ScopedSchemaGateway($inner, $scope, TableScopeScene::references($scope));
		$caps = $this->createMock(TablesWriteCapabilities::class);
		$caps->method('keys')->willReturn(['tables.native_schema_api', 'tables.native_sharing_api']);
		$caps->method('supports')->willReturn(true);
		$caps->method('profile')->willReturn('2.3.2');
		$config = (new InMemoryConfig())->mock($this);
		return new SchemaFlow($gateway, new PlanState($config), $policy, $this->createMock(TablesSessionGuard::class), $caps,
			new CapabilityRegistry([$caps], $this->createMock(LoggerInterface::class)));
	}
}
