<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Activity\WriteActivity;
use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Audit\WriteAudit;
use OCA\Mcp\Mcp\Audit\WriteAuditSetting;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\WriteRecords;
use OCA\Mcp\Tests\Unit\InMemoryAppConfig;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The registry is the only place that publishes: once per write that started, and never for anything else. */
final class WritePublicationTest extends TestCase {
	/** @var list<string> subjects of the published events, in order */
	private array $published = [];
	/** @var list<string> results in the audit log, in order */
	private array $audited = [];
	private bool $broken = false;
	private bool $auditBroken = false;
	private int $writes = 0;
	private GrantPolicy $policy;

	protected function setUp(): void {
		$this->policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$this->policy->setGrant('alice', 'files', 'read', true);
		$this->policy->setGrant('alice', 'files', 'edit', true);
	}

	public function testAConfirmedWriteIsPublishedOnce(): void {
		$this->call(static fn (): array => ToolResult::json(['id' => 1]));
		self::assertSame(['written'], $this->published);
	}

	public function testReadsPlansRefusalsAndInvalidCallsPublishNothing(): void {
		$done = static fn (): array => ToolResult::json(['id' => 1]);
		$this->call($done, 'a_read', []);
		$this->call($done, 'a_edit', []);
		$this->call($done, 'a_edit', ['confirm' => false]);
		$this->refused(fn () => $this->call($done, 'a_edit', ['confirm' => true, 'other' => 1]));
		$this->call(static fn () => throw new ToolFailure('Not allowed.'));
		$this->call(static fn () => throw new PlanChanged(['action' => 'a_edit', 'message' => 'It changed.']));
		$this->call(static fn (): array => ToolResult::error('Not found.'));
		$this->call(static fn (): array => ToolResult::json(['changed' => false]));
		$this->refused(fn () => $this->call(static fn () => throw new PolicyUnavailable()));
		$this->call(static fn () => throw new LockedException('/a'));
		$this->policy->setGrant('alice', 'files', 'edit', false);
		$this->refused(fn () => $this->call($done));
		self::assertSame([], $this->published);
	}

	public function testAWriteThatMayHaveHappenedIsPublishedAsIncompleteWithTheSameAnswer(): void {
		$refusal = $this->call(static fn () => throw new ToolFailure('Check it.'));
		$uncertain = $this->call(static fn () => throw new UncertainWriteFailure('Check it.'));
		$unexpected = $this->call(static fn () => throw new \RuntimeException('private'));
		self::assertSame($refusal, $uncertain);
		self::assertTrue($unexpected['isError']);
		self::assertSame(['incomplete', 'incomplete'], $this->published);
	}

	/** The person still gets the 503 or the lock message; only the Activity knows the write had happened. */
	public function testAPolicyOrALockThatFailsAfterTheEffectIsPublishedAsIncomplete(): void {
		$locked = $this->call(static fn () => UncertainWriteFailure::after(static fn () => throw new LockedException('/a')));
		self::assertSame($this->call(static fn () => throw new LockedException('/a')), $locked);
		self::assertSame(['incomplete'], $this->published);
		try {
			$this->call(static fn () => UncertainWriteFailure::after(static fn () => throw new PolicyUnavailable()));
			self::fail('the policy failure must reach the controller');
		} catch (PolicyUnavailable $unavailable) {
			self::assertSame(503, $unavailable->getCode());
		}
		self::assertSame(['incomplete', 'incomplete'], $this->published);
	}

	/** The receipt is the one the write returned, and the write is never repeated. */
	public function testAFailedPublicationDoesNotTouchTheReceipt(): void {
		$receipt = $this->call(static fn (): array => ToolResult::json(['id' => 1]));
		$this->broken = true;
		self::assertEquals($receipt, $this->call(static fn (): array => ToolResult::json(['id' => 1])));
		self::assertSame(['written'], $this->published);
		self::assertSame(['written', 'written'], $this->audited, 'the audit log does not depend on Activity');
		$this->broken = false;
		$this->auditBroken = true;
		self::assertEquals($receipt, $this->call(static fn (): array => ToolResult::json(['id' => 1])));
		self::assertSame(['written', 'written'], $this->published, 'Activity does not depend on the audit log');
		self::assertSame(3, $this->writes);
	}

	/** Both records keep the same writes, and only them. */
	protected function assertPostConditions(): void {
		if (!$this->broken && !$this->auditBroken) {
			self::assertSame($this->published, $this->audited);
		}
	}

	/**
	 * @param callable(): array<string, mixed> $effect answer of the tool
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed> answer of the registry
	 */
	private function call(callable $effect, string $tool = 'a_edit', array $arguments = ['confirm' => true]): array {
		$counted = function () use ($effect): array {
			$this->writes++;
			return $effect();
		};
		$module = new class($counted) implements ToolModule {
			/** @param callable(): array<string, mixed> $effect */
			public function __construct(private $effect) {}
			public function definitions(): array {
				$schema = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
				return [
					['name' => 'a_read', 'description' => 'r', 'inputSchema' => $schema, 'module' => 'files', 'operation' => 'read'],
					['name' => 'a_edit', 'description' => 'e', 'inputSchema' => $schema, 'module' => 'files', 'operation' => 'edit'],
				];
			}
			public function call(string $name, array $arguments, string $userId): array {
				return ($this->effect)();
			}
		};
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		return (new ToolRegistry([$module], $this->policy, $this->createMock(IAppManager::class), $users,
			$this->createMock(LoggerInterface::class), records: new WriteRecords($this->activity(), $this->audit())))->call($tool, $arguments, 'alice');
	}

	private function activity(): WriteActivity {
		$setting = new WriteActivitySetting((new InMemoryAppConfig())->worker($this));
		$setting->setEnabled(true);
		$manager = $this->createMock(IManager::class);
		$manager->method('generateEvent')->willReturnCallback(function (): IEvent {
			if ($this->broken) {
				throw new \RuntimeException('Activity is broken');
			}
			$event = $this->createMock(IEvent::class);
			foreach (['setApp', 'setType', 'setAuthor', 'setAffectedUser', 'setTimestamp', 'setGenerateNotification'] as $setter) {
				$event->method($setter)->willReturnSelf();
			}
			$event->method('setSubject')->willReturnCallback(function (string $subject) use ($event): IEvent {
				$this->published[] = $subject;
				return $event;
			});
			return $event;
		});
		return new WriteActivity($setting, new WriteOutcomeReader(), $manager, $this->appsWithActivity(), $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class));
	}

	private function audit(): WriteAudit {
		$setting = new WriteAuditSetting((new InMemoryAppConfig())->worker($this));
		$setting->setEnabled(true);
		$events = $this->createMock(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
			if ($this->auditBroken) {
				throw new \RuntimeException('The audit log is broken');
			}
			$this->audited[] = $event->getParameters()['result'];
		});
		return new WriteAudit($setting, new WriteOutcomeReader(), $events, $this->createMock(LoggerInterface::class));
	}

	private function appsWithActivity(): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(true);
		return $apps;
	}

	private function refused(callable $call): void {
		try {
			$answer = $call();
		} catch (\Throwable) {
			return;
		}
		self::assertTrue($answer['isError'] ?? false);
	}
}
