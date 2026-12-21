<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Mcp\Tools\PreviewsWrites;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WriteGateContractTest extends TestCase {
	/** Builds a concrete app class with real app collaborators and mocks for everything else. */
	private function build(string $class): object {
		if ($class === \OCA\Mcp\Modules\Mail\Integration\MailAttachmentProbe::class) {
			$apps = $this->createMock(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.10.11');
			return new \OCA\Mcp\Modules\Mail\Integration\MailAttachmentProbe($apps);
		}
		if ($class === \OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities::class) return \OCA\Mcp\Tests\Unit\Modules\Tables\SchemaCapabilityFixture::of($this->createMock(IAppManager::class));
		if ($class === \OCA\Mcp\Modules\Deck\Integration\DeckCapabilities::class) {
			$apps = $this->createMock(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturn('1.19.0');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			return new \OCA\Mcp\Modules\Deck\Integration\DeckCapabilities($apps, 35, static fn (): bool => true);
		}
		if ($class === \OCA\Mcp\Modules\Forms\Integration\StructureCapabilities::class) {
			$apps = $this->createMock(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.4.1');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			return new \OCA\Mcp\Modules\Forms\Integration\StructureCapabilities($apps, 35, static fn (): bool => true);
		}
		if ($class === \OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities::class) {
			$apps = $this->createMock(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturn('4.7.1');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			return new \OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities($apps, 35, static fn (): bool => true);
		}
		if ($class === \OCA\Mcp\Modules\Collectives\Integration\FoundingCapabilities::class) {
			$apps = $this->createMock(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturnCallback(static fn (string $app): string => $app === 'circles' ? '35.0.0' : '4.7.1');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			return new \OCA\Mcp\Modules\Collectives\Integration\FoundingCapabilities($apps,
				$this->build(\OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities::class), 35, static fn (): bool => true);
		}
		if ($class === \OCA\Mcp\Modules\Collectives\Integration\TeamsCapabilities::class) {
			$apps = $this->createMock(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturnCallback(static fn (string $app): string => $app === 'circles' ? '35.0.0' : '4.7.1');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			return new \OCA\Mcp\Modules\Collectives\Integration\TeamsCapabilities($apps,
				$this->build(\OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities::class), 35, static fn (): bool => true);
		}
		if ($class === \OCA\Mcp\Db\LogsGroupsMapper::class) {
			$db = new \OCA\Mcp\Tests\Unit\SqliteDatabase($this, [new \OCA\Mcp\Migration\Version001002Date20261008000000()]);
			return new \OCA\Mcp\Db\LogsGroupsMapper($db->connection(), (new \OCA\Mcp\Tests\Unit\InMemoryAppConfig())->worker($this));
		}
		$constructor = (new \ReflectionClass($class))->getConstructor();
		$args = [];
		foreach ($constructor?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			$name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
			if ($name === null || $type->isBuiltin()) {
				$args[] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : ($name === 'string' ? 'mcp' : null);
				continue;
			}
			$reflection = new \ReflectionClass($name);
			$args[] = str_starts_with($name, 'OCA\\Mcp\\') && $reflection->isInstantiable() ? $this->build($name) : $this->createMock($name);
		}
		return new $class(...$args);
	}

	private function registry(array $modules): ToolRegistry {
		$config = new InMemoryConfig();
		$policy = \OCA\Mcp\Tests\Unit\InMemoryConfig::policy($config->mock($this), new \OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore());
		foreach (GrantCatalog::CATALOG as $module => $operations) {
			foreach ($operations as $operation) {
				$policy->setGrant('alice', $module, $operation, true);
			}
		}
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));

		$logger = $this->createMock(LoggerInterface::class);
		return new ToolRegistry($modules, $policy, $apps, $users, $logger, capabilities: new \OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry([
			$this->build(\OCA\Mcp\Modules\Mail\Integration\MailAttachmentProbe::class),
			new \OCA\Mcp\Tests\Unit\Modules\Mail\MailReplyDiscoveryProbe(),
			$this->build(\OCA\Mcp\Modules\Deck\Integration\DeckCapabilities::class),
			$this->build(\OCA\Mcp\Modules\Forms\Integration\StructureCapabilities::class),
			\OCA\Mcp\Tests\Unit\Modules\Polls\PollsDiscoveryProbe::build($this),
			$this->build(\OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities::class),
			$this->build(\OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities::class),
			$this->build(\OCA\Mcp\Modules\Collectives\Integration\FoundingCapabilities::class),
			$this->build(\OCA\Mcp\Modules\Collectives\Integration\TeamsCapabilities::class),
			new \OCA\Mcp\Tests\Unit\Modules\Notifications\NotificationsDiscoveryProbe(),
			new \OCA\Mcp\Tests\Unit\Modules\Availability\AvailabilityDiscoveryProbe(),
			new \OCA\Mcp\Tests\Unit\Modules\Status\StatusDiscoveryProbe(),
			new \OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentImportDiscoveryProbe(),
		], $logger));
	}

	/**
	 * Synthesizes minimal arguments satisfying required properties in the schema.
	 */
	private function dummyArguments(array $schema): array {
		$args = [];
		$required = (array)($schema['required'] ?? []);
		$properties = (array)($schema['properties'] ?? []);
		foreach ($required as $propName) {
			if ($propName === WriteGate::CONFIRM) {
				continue;
			}
			$prop = (array)($properties[$propName] ?? []);
			$args[$propName] = $this->dummyValue($prop);
		}
		return $args;
	}

	private function dummyValue(array $rule): mixed {
		if (isset($rule['enum']) && is_array($rule['enum']) && $rule['enum'] !== []) {
			return $rule['enum'][0];
		}
		$type = $rule['type'] ?? 'string';
		if (is_array($type)) {
			$type = $type[0];
		}
		return match ($type) {
			'integer', 'number' => $rule['minimum'] ?? 1,
			'boolean' => false,
			'array' => WriteGateSamples::arrayValue($rule, fn (array $item): mixed => $this->dummyValue($item)),
			// A map (additionalProperties as a schema) gets one entry, keyed like a cell reference.
			'object' => is_array($rule['additionalProperties'] ?? null) ? ['A1' => $this->dummyValue($rule['additionalProperties'])] : $this->dummyArguments($rule),
			default => substr(str_pad('dummy', max(5, (int)($rule['minLength'] ?? 0)), 'x'), 0, (int)($rule['maxLength'] ?? PHP_INT_MAX)),
		};
	}

	public function testEveryWritingToolAcrossAllRegisteredModulesIsGatedWithConsistentSchemaAndAnnotations(): void {
		$modules = array_map(fn (string $class) => $this->build($class), Application::MODULES);
		$registry = $this->registry($modules);
		$listed = array_column($registry->list('alice'), null, 'name');

		$totalChecked = 0;
		$writesChecked = 0;

		foreach ($modules as $module) {
			$this->assertInstanceOf(ToolModule::class, $module);
			foreach ($module->definitions() as $definition) {
				$totalChecked++;
				$name = $definition['name'];
				$isWrite = WriteGate::isWrite($definition);

				if (!$isWrite) {
					$this->assertSame('read', $definition['operation'], "$name is marked as non-write but has operation {$definition['operation']}");
					continue;
				}

				$writesChecked++;
				$this->assertArrayHasKey($name, $listed, "Writing tool $name must be listed");
				$listedTool = $listed[$name];
				$properties = (array)($listedTool['inputSchema']['properties'] ?? []);

				// 1. Confirm property in schema, unless the write declared that it runs on the authorized call
				if (!WriteGate::requiresConfirmation($definition)) {
					$this->assertArrayNotHasKey(WriteGate::CONFIRM, $properties, "$name declared requiresConfirmation: false, so it must not publish 'confirm'");
					$this->assertSame(false, $definition['requiresConfirmation'] ?? null, "$name must declare the exemption in its definition");
				} else {
					$this->assertArrayHasKey(WriteGate::CONFIRM, $properties, "$name must have 'confirm' in properties");
					$confirm = $properties[WriteGate::CONFIRM];
					$this->assertSame('boolean', $confirm['type'], "$name: confirm must be boolean");
					$this->assertSame(CommonMessages::confirmParameter(), $confirm['description'], "$name: confirm must have standard message");
					$this->assertArrayNotHasKey('const', $confirm, "$name: confirm must not have const");
					$this->assertNotContains(WriteGate::CONFIRM, $listedTool['inputSchema']['required'] ?? [], "$name: confirm must never be required");
				}

				// 2. Annotations
				$annotations = $listedTool['annotations'];
				$this->assertFalse($annotations['readOnlyHint'], "$name: readOnlyHint must be false for write tools");
				// Only the chat attachment tools download from outside the instance (UP-65b); every other write stays inside it.
				$this->assertSame(in_array($name, ['files_import_attachment', 'files_replace_with_attachment'], true), $annotations['openWorldHint'], "$name: openWorldHint is true only for the attachment tools");
				$expectedDestructive = in_array($definition['operation'], ['delete', 'restore', 'transfer', 'move', 'edit', 'replace', 'reply', 'attach', 'quote'], true)
					|| in_array($name, ['talk_create_group'], true)
					|| ($definition['destructiveHint'] ?? false) === true;
				$this->assertSame($expectedDestructive, $annotations['destructiveHint'], "$name: destructiveHint mismatch");
				$this->assertSame($definition['operation'] === 'restore', $annotations['idempotentHint'], "$name: idempotentHint mismatch");
			}
		}

		$this->assertGreaterThan(20, $totalChecked, 'Total tools should be greater than 20');
		$this->assertGreaterThan(10, $writesChecked, 'Write tools should be greater than 10');
	}

	/**
	 * Every module of the app writes something, so every one describes its own plan and none falls back to the
	 * generic one. Read from the class, because Calendar only lists its writes after the selftest.
	 */
	public function testContactsAndTasksWritesAreRegisteredWithCorrectGrantOperations(): void {
		$definitions=[];
		foreach(Application::MODULES as $class) {
			foreach($this->build($class)->definitions() as $definition) { $definitions[$definition['name']]=$definition; }
		}
		foreach([
			'contacts_create_contact'=>'create','contacts_edit_contact'=>'edit','contacts_delete_contact'=>'delete',
			'tasks_create_task'=>'create','tasks_edit_task'=>'edit','tasks_complete_task'=>'edit','tasks_delete_task'=>'delete',
		] as $name=>$operation) {
			self::assertArrayHasKey($name,$definitions);
			self::assertSame($operation,$definitions[$name]['operation']);
			self::assertTrue(WriteGate::isWrite($definitions[$name]));
		}
	}

	public function testEveryModuleDescribesItsOwnPlan(): void {
		foreach (Application::MODULES as $moduleClass) {
			// A module whose tools only read (people search) has no plan to describe.
			$writes = array_filter($this->build($moduleClass)->definitions(), static fn (array $definition) => WriteGate::isWrite($definition));
			if ($writes === []) {
				continue;
			}
			$this->assertTrue(is_subclass_of($moduleClass, PreviewsWrites::class), "$moduleClass must implement PreviewsWrites");
		}
	}

	public function testCallingEveryWritingToolWithoutConfirmNeverExecutesAndReturnsRequiresConfirmation(): void {
		foreach (Application::MODULES as $moduleClass) {
			$realModule = $this->build($moduleClass);
			$this->assertInstanceOf(ToolModule::class, $realModule);

			foreach ($realModule->definitions() as $definition) {
				if (!WriteGate::isWrite($definition)) {
					continue;
				}
				if (!WriteGate::requiresConfirmation($definition)) {
					// A write that declared requiresConfirmation: false runs on the authorized call; it is covered by
					// testAFictitiousImmediateWriteToolRunsOnTheAuthorizedCall and its own module tests.
					continue;
				}

				$name = $definition['name'];
				$calledSpy = false;

				// Create a spy wrapper for the module that intercepts call()
				if ($realModule instanceof PreviewsWrites) {
					$spyModule = new class($realModule, $calledSpy) implements ToolModule, PreviewsWrites {
						public function __construct(private ToolModule $inner, private bool &$called) {}
						public function definitions(): array { return $this->inner->definitions(); }
						public function call(string $name, array $arguments, string $userId): array {
							$this->called = true;
							return $this->inner->call($name, $arguments, $userId);
						}
						public function preview(string $name, array $arguments, string $userId): array {
							/** @var PreviewsWrites $inner */
							$inner = $this->inner;
							try {
								return $inner->preview($name, $arguments, $userId);
							} catch (\Throwable) {
								return ['action' => $name, 'previewed' => true];
							}
						}
					};
				} else {
					$spyModule = new class($realModule, $calledSpy) implements ToolModule {
						public function __construct(private ToolModule $inner, private bool &$called) {}
						public function definitions(): array { return $this->inner->definitions(); }
						public function call(string $name, array $arguments, string $userId): array {
							$this->called = true;
							return $this->inner->call($name, $arguments, $userId);
						}
					};
				}

				$registry = $this->registry([$spyModule]);
				$published = WriteGate::publish($definition);
				$dummyArgs = $this->dummyArguments($published['inputSchema']);

				// Call without confirm
				$result = $registry->call($name, $dummyArgs, 'alice');
				$this->assertFalse($calledSpy, "Tool $name must NOT invoke module call() without confirm: true");
				$this->assertArrayNotHasKey('isError', $result, "Tool $name plan must not be an error");

				$body = $result['structuredContent'];
				$this->assertNull(json_decode($result['content'][0]['text'], true), $name . ' plan text must not be JSON');
				$this->assertTrue($body['requiresConfirmation'] ?? false, "Tool $name response must contain requiresConfirmation: true");
				$this->assertSame($name, $body['tool'] ?? $body['action'] ?? null, "Tool $name response must identify the tool");

				// Call with confirm => false
				$resultFalse = $registry->call($name, $dummyArgs + ['confirm' => false], 'alice');
				$this->assertFalse($calledSpy, "Tool $name must NOT invoke module call() with confirm: false");
				$bodyFalse = $resultFalse['structuredContent'];
				$this->assertTrue($bodyFalse['requiresConfirmation'] ?? false, "Tool $name response with confirm: false must contain requiresConfirmation: true");
			}
		}
	}

	public function testFictitiousWritingToolAddedToRegistryIsBlockedAutomatically(): void {
		$executed = false;
		$fakeModule = new class($executed) implements ToolModule {
			public function __construct(public bool &$executed) {}

			public function definitions(): array {
				return [[
					'name' => 'fake_write_tool',
					'description' => 'A fictitious write tool to test automatic gating',
					'module' => 'files',
					'operation' => 'create',
					'inputSchema' => [
						'type' => 'object',
						'properties' => [
							'item' => ['type' => 'string'],
						],
						'required' => ['item'],
						'additionalProperties' => false,
					],
				]];
			}

			public function call(string $name, array $arguments, string $userId): array {
				$this->executed = true;
				return ToolResult::json(['created' => $arguments['item']]);
			}
		};

		$registry = $this->registry([$fakeModule]);

		// 1. Check listed schema and annotations
		$listed = array_column($registry->list('alice'), null, 'name');
		$this->assertArrayHasKey('fake_write_tool', $listed);
		$tool = $listed['fake_write_tool'];
		$this->assertArrayHasKey('confirm', $tool['inputSchema']['properties']);
		$this->assertSame('boolean', $tool['inputSchema']['properties']['confirm']['type']);
		$this->assertNotContains('confirm', $tool['inputSchema']['required'] ?? []);
		$this->assertFalse($tool['annotations']['readOnlyHint']);

		// 2. Call without confirm: should NOT execute and should return plan
		$result = $registry->call('fake_write_tool', ['item' => 'test-item'], 'alice');
		$this->assertFalse($executed, 'Execution must not happen without confirm: true');
		$body = $result['structuredContent'];
		$this->assertTrue($body['requiresConfirmation']);
		$this->assertSame('fake_write_tool', $body['tool']);
		$this->assertSame('test-item', $body['arguments']['item']);
		$this->assertSame(CommonMessages::planNothingChanged(), $body['message']);

		// 3. Call with confirm: false: should NOT execute
		$resultFalse = $registry->call('fake_write_tool', ['item' => 'test-item', 'confirm' => false], 'alice');
		$this->assertFalse($executed, 'Execution must not happen with confirm: false');
		$bodyFalse = $resultFalse['structuredContent'];
		$this->assertTrue($bodyFalse['requiresConfirmation']);

		// 4. Call with confirm: true: should execute!
		$resultConfirmed = $registry->call('fake_write_tool', ['item' => 'test-item', 'confirm' => true], 'alice');
		$this->assertTrue($executed, 'Execution MUST happen with confirm: true');
		$bodyConfirmed = json_decode($resultConfirmed['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('test-item', $bodyConfirmed['created']);
	}

	public function testAFictitiousImmediateWriteToolRunsOnTheAuthorizedCall(): void {
		$executed = false;
		$fakeModule = new class($executed) implements ToolModule {
			public function __construct(public bool &$executed) {}

			public function definitions(): array {
				return [[
					'name' => 'fake_immediate_write_tool',
					'description' => 'A fictitious write tool that declared requiresConfirmation: false',
					'module' => 'files',
					'operation' => 'create',
					'requiresConfirmation' => false,
					'inputSchema' => [
						'type' => 'object',
						'properties' => [
							'item' => ['type' => 'string'],
						],
						'required' => ['item'],
						'additionalProperties' => false,
					],
				]];
			}

			public function call(string $name, array $arguments, string $userId): array {
				$this->executed = true;
				return ToolResult::json(['created' => $arguments['item']]);
			}
		};

		$registry = $this->registry([$fakeModule]);

		// 1. The listed schema carries no confirm argument, but the write annotations stay
		$listed = array_column($registry->list('alice'), null, 'name');
		$this->assertArrayHasKey('fake_immediate_write_tool', $listed);
		$tool = $listed['fake_immediate_write_tool'];
		$this->assertArrayNotHasKey('confirm', (array)($tool['inputSchema']['properties'] ?? []));
		$this->assertFalse($tool['annotations']['readOnlyHint']);

		// 2. The authorized call runs immediately, without a plan and without confirm
		$result = $registry->call('fake_immediate_write_tool', ['item' => 'test-item'], 'alice');
		$this->assertTrue($executed, 'An immediate write MUST execute on the authorized call');
		$this->assertArrayNotHasKey('isError', $result);
		$body = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('test-item', $body['created']);
		$this->assertArrayNotHasKey('requiresConfirmation', $result['structuredContent'] ?? []);

		// 3. A confirm argument is not part of the schema and is refused by the validation
		$this->expectException(\InvalidArgumentException::class);
		$registry->call('fake_immediate_write_tool', ['item' => 'test-item', 'confirm' => true], 'alice');
	}
}
