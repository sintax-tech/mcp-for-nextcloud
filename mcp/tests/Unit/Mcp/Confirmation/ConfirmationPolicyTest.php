<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Confirmation;

use OCA\Mcp\Mcp\Confirmation\{ConfirmationAudit, ConfirmationPolicies, ConfirmationPolicy, PrivateCreationBoundary, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Exercises the actual policy repository and gate with isolated native dependencies. */
final class ConfirmationPolicyTest extends TestCase {
	/** @var array<string,array<string,mixed>> in-memory configuration */
	private array $values = [];

	/** @return ConfirmationPolicies policy store using real config key and membership behaviour */
	private function policies(): ConfirmationPolicies {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getKeys')->willReturnCallback(fn (): array => array_keys($this->values));
		$config->method('getValueArray')->willReturnCallback(fn (string $app, string $key): array => $this->values[$key] ?? []);
		$config->method('setValueArray')->willReturnCallback(function (string $app, string $key, array $row): bool {
			$this->values[$key] = $row;
			return true;
		});
		$config->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->values[$key]);
		});
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $user, string $group): bool =>
			$user === 'alice' && $group === 'automation');
		return new ConfirmationPolicies($config, $groups);
	}

	/** @return void authorized notification uses one plan, one audit without contents, and one effect */
	public function testSelfNotificationAndRevocation(): void {
		$policies = $this->policies();
		$id = $policies->add(ConfirmationPolicy::fromArray(['operation' => 'notifications_send', 'groups' => ['automation']]));
		$boundary = $this->createMock(PrivateCreationBoundary::class);
		$boundary->expects(self::never())->method('run');
		$events = $this->createMock(IEventDispatcher::class);
		$events->expects(self::once())->method('dispatchTyped');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with('MCP confirmation waived before write: actor={actor} operation={operation} target={target} policy={policy}',
			['app' => 'mcp', 'actor' => 'alice', 'operation' => 'notifications_send', 'target' => 'alice', 'policy' => $id]);
		$gate = new WriteGate($policies, $boundary, new ConfirmationAudit($events, $logger));
		$calls = [];
		$plan = static function () use (&$calls): array {
			$calls[] = 'plan';
			return ['recipient' => 'alice'];
		};
		$write = static function () use (&$calls): array {
			$calls[] = 'write';
			return ToolResult::json(['outcome' => 'sent']);
		};
		self::assertNull($gate->waive('notifications_send', ['subject' => 'private'], 'bob', $plan, $write));
		self::assertNull($gate->waive('notifications_send', ['subject' => 'private', 'confirm' => false], 'alice', $plan, $write));
		$receipt = $gate->waive('notifications_send', ['subject' => 'private'], 'alice', $plan, $write);
		self::assertSame(['outcome' => 'sent', 'confirmationWaivedBy' => $id], json_decode($receipt['content'][0]['text'], true));
		$policies->revoke($id);
		self::assertNull($gate->waive('notifications_send', ['subject' => 'private'], 'alice', $plan, $write));
		self::assertSame(['plan', 'write'], $calls);
	}

	/** @return void file creation requires a matching scope, limits, plan and private native boundary */
	public function testFileCreationUsesClosedAllowlistAndNativeBoundary(): void {
		$policies = $this->policies();
		$policy = ['operation' => 'files_create', 'folder' => '/Automation', 'users' => ['alice'], 'maxBytes' => 4, 'extensions' => ['md']];
		$id = $policies->add(ConfirmationPolicy::fromArray($policy));
		$boundary = $this->createMock(PrivateCreationBoundary::class);
		$boundary->expects(self::exactly(2))->method('run')->willReturnCallback(
			static fn (string $actor, string $path, callable $effect): ?array => $path === '/Automation/private.md' ? $effect() : null);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');
		$gate = new WriteGate($policies, $boundary, new ConfirmationAudit($this->createMock(IEventDispatcher::class), $logger));
		foreach (['/Automation-sibling/report.md', '/Other/report.md', '/Automation/report.json', '/Automation/shared.md'] as $path) {
			self::assertNull($gate->waive('files_create', ['path' => $path, 'content' => '1234'], 'alice',
				static fn (): array => ['path' => $path], static fn () => self::fail('Effect escaped the policy')));
		}
		$path = '/Automation/private.md';
		$plan = static fn (): array => ['path' => $path];
		self::assertNull($gate->waive('files_create', ['path' => $path, 'content' => '12345'], 'alice', $plan, static fn () => self::fail()));
		self::assertNull($gate->waive('files_create', ['path' => $path, 'content' => '', 'confirm_shared' => true], 'alice', $plan, static fn () => self::fail()));
		self::assertNull($gate->waive('files_delete', ['path' => $path], 'alice', $plan, static fn () => self::fail()));
		$receipt = $gate->waive('files_create', ['path' => $path, 'content' => '1234'], 'alice', $plan, static fn (): array => ToolResult::json(['path' => $path]));
		self::assertSame($id, json_decode($receipt['content'][0]['text'], true)['confirmationWaivedBy']);
		$this->expectException(\InvalidArgumentException::class);
		$gate->waive('files_create', ['path' => '/Automation/../private.md', 'content' => '1234'], 'alice', $plan, static fn () => self::fail());
	}
}
