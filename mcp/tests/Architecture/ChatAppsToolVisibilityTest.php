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

	/** The raw metadata field cannot opt a legacy definition into app calls. */
	public function testLegacyModuleCannotBypassTheDeclarationUsingRawMetadata(): void {
		$module = $this->createMock(ToolModule::class);
		$module->method('definitions')->willReturn([[
			'name' => 'notes_test_write', 'operation' => 'edit', '_meta' => ['ui' => ['visibility' => ['app']]],
		]]);
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Use ToolUi to declare MCP Apps');
		ToolUi::definitions($module);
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
	/** @return ToolDefinition intentionally unsafe declaration */
	public static function definition(): ToolDefinition {
		return new ToolDefinition('notes_test_write', 'notes', 'edit', 'Test write', [], ui: new ToolUi(visibility: ['model', 'app']));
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
