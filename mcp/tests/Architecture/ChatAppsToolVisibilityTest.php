<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Architecture;

use LogicException;
use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Protocol\ConnectionStatusTool;
use OCA\Mcp\Mcp\Tools\{CatalogModule, ToolContext, ToolDefinition, ToolModule, WriteTool};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every tool callable by a packaged view has an explicit read-only declaration. */
final class ChatAppsToolVisibilityTest extends TestCase {
	/** Run the invariant against all definitions, including writes hidden by installation or user policy. */
	public function testAllAppCallableToolsAreReadOnly(): void {
		$definitions = [ConnectionStatusTool::definition()];
		foreach (Application::MODULES as $module) {
			array_push($definitions, ...$module::toolDefinitions());
		}
		$callable = [];
		foreach ($definitions as $definition) {
			if (in_array('app', $definition->ui?->visibility ?? [], true)) {
				self::assertFalse(WriteGate::isWrite($definition->toArray()), $definition->name);
				$callable[] = $definition->name;
			}
		}
		self::assertContains(ConnectionStatusTool::NAME, $callable);
		self::assertSame(['model'], (new ToolUi())->metadata()['ui']['visibility']);
	}

	/** A write implementing WriteTool still cannot be registered with app visibility. */
	public function testCatalogRefusesWritingToolWithAppVisibility(): void {
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('A writing tool cannot be callable by an MCP App: notes_test_write');
		ChatAppsWriteFixture::toolDefinitions();
	}

	/** @return iterable<string, array{array<string, mixed>}> raw metadata that cannot opt a tool into view features */
	public static function forbiddenRawMetadata(): iterable {
		yield 'nested UI' => [['ui' => ['visibility' => ['app']]]];
		yield 'flat resource URI' => [['ui/resourceUri' => 'ui://mcp/fixture']];
		yield 'output template' => [['openai/outputTemplate' => 'ui://mcp/fixture']];
		yield 'widget access' => [['openai/widgetAccessible' => true]];
		yield 'private widget tool' => [['openai/visibility' => 'private']];
		yield 'unreviewed extension' => [['example.com/visibility' => 'app']];
	}

	/** @param array<string, mixed> $metadata raw view metadata on a catalog write */
	#[DataProvider('forbiddenRawMetadata')]
	public function testCatalogRefusesRawViewMetadata(array $metadata): void {
		ChatAppsWritingToolFixture::$metadata = $metadata;
		try {
			$this->expectException(LogicException::class);
			$this->expectExceptionMessage('Use ToolUi to declare MCP Apps');
			ChatAppsWriteFixture::toolDefinitions();
		} finally {
			ChatAppsWritingToolFixture::$metadata = [];
		}
	}

	/** @param array<string, mixed> $metadata raw view metadata on a legacy write */
	#[DataProvider('forbiddenRawMetadata')]
	public function testLegacyModuleRefusesRawViewMetadata(array $metadata): void {
		$module = $this->createMock(ToolModule::class);
		$module->method('definitions')->willReturn([[
			'name' => 'notes_test_write', 'operation' => 'edit', '_meta' => $metadata,
		]]);
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Use ToolUi to declare MCP Apps');
		ToolUi::definitions($module);
	}

	/** Publish upload hints while dropping all view fields when the admin switch is off. */
	public function testMetadataPublicationWithViewsDisabled(): void {
		$definition = [
			'ui' => new ToolUi(resourceUri: 'ui://mcp/fixture'),
			'_meta' => ['openai/fileParams' => ['file'], 'openai/widgetAccessible' => true],
		];
		self::assertSame(['_meta' => ['openai/fileParams' => ['file']]], ToolUi::publish($definition, false));
	}

}

/** Catalog that violates the app visibility rule. */
final class ChatAppsWriteFixture extends CatalogModule {
	/** @return list<class-string<WriteTool>> mutant class */
	public static function catalog(): array {
		return [ChatAppsWritingToolFixture::class];
	}
}

/** Valid write interface with an invalid visibility declaration. */
final class ChatAppsWritingToolFixture implements WriteTool {
	/** @var array<string, mixed> raw metadata mutant, or empty to test the declared visibility */
	public static array $metadata = [];

	/** @return ToolDefinition intentionally unsafe declaration */
	public static function definition(): ToolDefinition {
		return new ToolDefinition('notes_test_write', 'notes', 'edit', 'Test write', [],
			meta: self::$metadata, ui: self::$metadata === [] ? new ToolUi(visibility: ['model', 'app']) : null);
	}

	/** @param array<string, mixed> $arguments tool args @param ToolContext $context authenticated caller @return array<string, mixed> plan */
	public function preview(array $arguments, ToolContext $context): array {
		return [];
	}

	/** @param array<string, mixed> $arguments tool args @param ToolContext $context authenticated caller @return array<string, mixed> result */
	public function execute(array $arguments, ToolContext $context): array {
		return [];
	}
}
