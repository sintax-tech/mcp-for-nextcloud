<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools;

use LogicException;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\UnknownToolException;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A tool that declares `grantAllOf` is listed and callable only while its operation and every conjunct are granted,
 * in discovery and on every call, and an unreadable policy is never an allow. Its `_meta` is published in tools/list
 * only while it is listed; tools without either field keep their exact published shape.
 */
final class GrantConjunctionTest extends TestCase {
	/** @var list<string> tools that reached the module */
	public array $calls = [];
	private IConfig $config;
	private GrantPolicy $policy;

	protected function setUp(): void {
		$this->config = (new InMemoryConfig())->mock($this);
		$this->policy = InMemoryConfig::policy($this->config, new InMemoryOAuthStore());
	}

	/** @return iterable<string, array{list<string>, bool}> granted operations and whether the conjunct tool is listed */
	public static function grants(): iterable {
		yield 'none' => [[], false];
		yield 'operation only' => [['import_url'], false];
		yield 'conjunct only' => [['create'], false];
		yield 'both' => [['import_url', 'create'], true];
	}

	/**
	 * @param list<string> $granted files operations granted to alice
	 * @param bool $listed whether the conjunct tool must be listed and callable
	 * @return void discovery and the call agree: one grant of the two neither lists nor calls the tool
	 */
	#[DataProvider('grants')]
	public function testDiscoveryAndCallNeedEveryGrant(array $granted, bool $listed): void {
		foreach ($granted as $operation) {
			$this->policy->setGrant('alice', 'files', $operation, true);
		}
		$registry = $this->registry();
		$names = array_column($registry->list('alice'), 'name');
		self::assertSame($listed, in_array('x_import', $names, true));
		try {
			$registry->call('x_import', ['confirm' => true], 'alice');
			self::assertTrue($listed, 'A call reached the tool without every grant');
			self::assertSame(['x_import'], $this->calls);
		} catch (UnknownToolException) {
			self::assertFalse($listed);
			self::assertSame([], $this->calls);
		}
	}

	/** @return void the metadata is published only for the tool that declares it, and only while it is listed */
	public function testMetaIsPublishedOnlyForTheListedToolThatDeclaresIt(): void {
		$this->policy->setGrant('alice', 'files', 'create', true);
		$tools = array_column($this->registry()->list('alice'), null, 'name');
		self::assertArrayNotHasKey('x_import', $tools);
		self::assertArrayNotHasKey('_meta', $tools['y_create']);
		$this->policy->setGrant('alice', 'files', 'import_url', true);
		$tools = array_column($this->registry()->list('alice'), null, 'name');
		self::assertSame(['openai/fileParams' => ['file']], $tools['x_import']['_meta']);
		self::assertArrayNotHasKey('_meta', $tools['y_create']);
		self::assertArrayNotHasKey('grantAllOf', $tools['x_import']);
	}

	/** @return void the guide names the conjunct grant of the tool that has one */
	public function testGuideNamesTheConjunct(): void {
		$this->policy->setGrant('alice', 'files', 'create', true);
		$this->policy->setGrant('alice', 'files', 'import_url', true);
		$guide = $this->registry()->call('mcp_guide', ['tool' => 'x_import'], 'alice');
		self::assertStringContainsString('Grant operation: `import_url`. Also needs `create`.', $guide['content'][0]['text']);
	}

	/** @return void a conjunct that cannot be read never lists the tool and never lets the call in */
	public function testUnreadableConjunctIsNeverAnAllow(): void {
		$this->policy->setGrant('alice', 'files', 'import_url', true);
		$this->policy->setGrant('alice', 'files', 'create', true);
		$registry = $this->registry();
		$writer = InMemoryConfig::writer($this->config);
		(new \ReflectionProperty($writer, 'context'))->getValue($writer)->usable = false;
		try {
			$registry->call('x_import', ['confirm' => true], 'alice');
			self::fail('An unreadable policy admitted the call');
		} catch (PolicyUnavailable) {
			self::assertSame([], $this->calls);
		}
	}

	/** @return void a conjunct outside the catalog fails the definition when it is built */
	public function testUnknownConjunctFailsTheDefinition(): void {
		$this->expectException(LogicException::class);
		new ToolDefinition('z_import', 'files', 'import_url', 'test', ['type' => 'object', 'properties' => new \stdClass()], grantAllOf: ['fly']);
	}

	/** @return void only the attachment tools announce the open world; every other tool keeps false */
	public function testOpenWorldOnlyForTheAttachmentTools(): void {
		self::assertTrue(ToolPresentation::annotations('files_import_attachment', 'import_url')['openWorldHint']);
		self::assertTrue(ToolPresentation::annotations('files_replace_with_attachment', 'import_url')['openWorldHint']);
		self::assertFalse(ToolPresentation::annotations('files_upload', 'create')['openWorldHint']);
		self::assertFalse(ToolPresentation::annotations('x_import', 'import_url')['openWorldHint']);
	}

	/** @return ToolRegistry one module with x_import (import_url + create, with `_meta`) and y_create (create) */
	private function registry(): ToolRegistry {
		$module = new class($this) implements ToolModule {
			public function __construct(private GrantConjunctionTest $test) {
			}
			public function definitions(): array {
				$schema = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
				return [
					(new ToolDefinition('x_import', 'files', 'import_url', 'test', $schema, grantAllOf: ['create'], meta: ['openai/fileParams' => ['file']]))->toArray(),
					(new ToolDefinition('y_create', 'files', 'create', 'test', $schema))->toArray(),
				];
			}
			public function call(string $name, array $arguments, string $userId): array {
				$this->test->calls[] = $name;
				return ['content' => [['type' => 'text', 'text' => 'ok']]];
			}
		};
		return new ToolRegistry([$module], $this->policy, $this->createMock(IAppManager::class), $this->createMock(IUserManager::class), new NullLogger());
	}
}
