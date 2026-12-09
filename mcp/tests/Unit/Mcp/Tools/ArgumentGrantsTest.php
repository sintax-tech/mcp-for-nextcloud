<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools;

use InvalidArgumentException;
use LogicException;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An argument with its own grant is admitted by the registry from its presence alone, after the tool itself is allowed
 * and before its content is validated: without the grant the plan and the confirmed call read the refusal of that
 * grant, never a validation error; with it, validation runs as before; a policy that cannot be read answers 503. A
 * tool without argument grants behaves exactly as before, and a definition naming an unknown argument or operation
 * fails when it is built.
 */
final class ArgumentGrantsTest extends TestCase {
	/** @var list<array{string, array<string, mixed>}> calls that reached the module */
	public array $calls = [];
	private IConfig $config;
	private GrantPolicy $policy;

	protected function setUp(): void {
		$this->config = (new InMemoryConfig())->mock($this);
		$this->policy = InMemoryConfig::policy($this->config, new InMemoryOAuthStore());
		$this->policy->setGrant('alice', 'calendar', 'create', true);
	}

	/** @return iterable<string, array{array<string, mixed>}> the plan and the confirmed call */
	public static function phases(): iterable {
		yield 'plan' => [[]];
		yield 'confirmed call' => [['confirm' => true]];
	}

	/**
	 * @param array<string, mixed> $phase extra argument of the phase
	 * @return void without the grant, even an invalid value reads the refusal of the grant and reaches nothing
	 */
	#[DataProvider('phases')]
	public function testWithoutTheGrantThePresenceIsRefusedBeforeValidation(array $phase): void {
		$result = $this->registry()->call('x_create', ['recurrence' => ['count' => 0]] + $phase, 'alice');
		self::assertTrue($result['isError'] ?? false);
		self::assertSame(ArgumentGrants::message('recurrence', 'calendar.external_guests'), $result['content'][0]['text']);
		self::assertSame([], $this->calls);
	}

	/**
	 * @return void with the grant the content is validated as before, and a valid call reaches the module
	 */
	public function testWithTheGrantTheContentIsValidatedAsBefore(): void {
		$this->policy->setGrant('alice', 'calendar', 'external_guests', true);
		try {
			$this->registry()->call('x_create', ['recurrence' => ['count' => 0], 'confirm' => true], 'alice');
			self::fail('An invalid value passed validation');
		} catch (InvalidArgumentException) {
			self::assertSame([], $this->calls);
		}
		$this->registry()->call('x_create', ['recurrence' => ['count' => 2], 'confirm' => true], 'alice');
		self::assertSame('x_create', $this->calls[0][0]);
	}

	/**
	 * @return void without the argument the grant is not read and the call is the one it always was
	 */
	public function testAbsentArgumentNeedsNoGrant(): void {
		$this->registry()->call('x_create', ['confirm' => true], 'alice');
		self::assertSame([['x_create', ['confirm' => true]]], $this->calls);
	}

	/**
	 * @return void a tool without argument grants keeps its behavior: the same argument needs no extra grant there
	 */
	public function testToolWithoutArgumentGrantsIsUnchanged(): void {
		$this->registry()->call('y_create', ['recurrence' => ['count' => 2], 'confirm' => true], 'alice');
		self::assertSame('y_create', $this->calls[0][0]);
		self::assertArrayNotHasKey('argumentGrants', self::definition('y_create', [])->toArray());
	}

	/**
	 * @return void a policy that cannot be read is never an allow: the request fails as unavailable
	 */
	public function testUnreadablePolicyIsUnavailableNotAllowed(): void {
		$registry = $this->registry();
		$writer = InMemoryConfig::writer($this->config);
		(new \ReflectionProperty($writer, 'context'))->getValue($writer)->usable = false;
		try {
			$registry->call('x_create', ['recurrence' => ['count' => 2], 'confirm' => true], 'alice');
			self::fail('An unreadable policy admitted the argument');
		} catch (PolicyUnavailable) {
			self::assertSame([], $this->calls);
		}
	}

	/** @return iterable<string, array{array<string, string>}> argument grants a definition must refuse */
	public static function invalidGrants(): iterable {
		yield 'operation outside the catalog' => [['recurrence' => 'repeat']];
		yield 'argument outside the schema' => [['repeat' => 'external_guests']];
	}

	/**
	 * @param array<string, string> $grants argument grants
	 * @return void the definition fails when it is built, so a catalog cannot load with it
	 */
	#[DataProvider('invalidGrants')]
	public function testInvalidArgumentGrantFailsTheDefinition(array $grants): void {
		$this->expectException(LogicException::class);
		self::definition('z_create', $grants);
	}

	/**
	 * @param string $name tool name
	 * @param array<string, string> $grants argument grants
	 * @return ToolDefinition a Calendar create with an optional `recurrence` object
	 */
	public static function definition(string $name, array $grants): ToolDefinition {
		return new ToolDefinition($name, 'calendar', 'create', 'test', [
			'type' => 'object', 'additionalProperties' => false,
			'properties' => ['recurrence' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['count' => ['type' => 'integer', 'minimum' => 1]]]],
		], argumentGrants: $grants);
	}

	/**
	 * @return ToolRegistry a registry over one module with x_create (recurrence needs calendar.external_guests) and y_create
	 */
	private function registry(): ToolRegistry {
		$module = new class($this) implements ToolModule {
			public function __construct(private ArgumentGrantsTest $test) {
			}
			public function definitions(): array {
				return [ArgumentGrantsTest::definition('x_create', ['recurrence' => 'external_guests'])->toArray(), ArgumentGrantsTest::definition('y_create', [])->toArray()];
			}
			public function call(string $name, array $arguments, string $userId): array {
				$this->test->calls[] = [$name, $arguments];
				return ['content' => [['type' => 'text', 'text' => 'ok']]];
			}
		};
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		return new ToolRegistry([$module], $this->policy, $apps, $users, new NullLogger());
	}
}
