<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\ResourceScope\{NativeTables, TablesObjectScope};
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Tables\TablesToolCatalog;
use OCA\Mcp\Modules\Tables\Reading as Read;
use OCA\Mcp\Modules\Tables\Writing as Write;
use OCA\Mcp\Modules\Tables\Integration as Native;
use OCA\Mcp\Tests\Architecture\Construction\{Registrations, ServiceResolver};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** Closed inventory of public entry points plus actual container construction; additions must be classified. */
final class TablesScopeInventoryTest extends TestCase {
	/** Parent facade => [effective decorator, complete public operation set]. */
	private const FACADES = [
		Read\TablesDiscovery::class => [Read\ScopedTablesDiscovery::class, ['tables']],
		Read\ViewsDiscovery::class => [Read\ScopedViewsDiscovery::class, ['views']],
		Read\ColumnLookup::class => [Read\ScopedColumnLookup::class, ['forTable', 'forView']],
		Read\RowReader::class => [Read\ScopedRowReader::class, ['page']],
		Read\DiscoveryShapes::class => [Read\ScopedDiscoveryShapes::class, ['table', 'view']],
		Write\RowWriteColumns::class => [Write\ScopedRowWriteColumns::class, ['target']],
		Write\RowCurrentState::class => [Write\ScopedRowCurrentState::class, ['read']],
		Write\RowWriter::class => [Write\ScopedRowWriter::class, ['write']],
		Write\RelationWriteGate::class => [Write\ScopedRelationWriteGate::class, ['check']],
		Write\ViewDefaultsGate::class => [Write\ScopedViewDefaultsGate::class, ['referenced', 'resolve']],
		Native\SchemaGateway::class => [Native\ScopedSchemaGateway::class, ['apply', 'observe', 'prepare']],
		Native\SchemaTargetReader::class => [Native\ScopedSchemaTargetReader::class, ['columns', 'shares', 'target']],
	];
	/** Lower-level operations reachable only through the decorated facades and typed schema Actions. */
	private const INTERNAL = [
		Native\SchemaNativeWriter::class => ['createColumn', 'createTable', 'createView', 'shareNode', 'unshareNode', 'updateColumn', 'updateTable', 'updateView'],
		Native\SchemaPreparation::class => ['base', 'column', 'revocation', 'sharing', 'view'],
		Native\SchemaObservation::class => ['columnCreated', 'node', 'revocation', 'sharing'],
		Native\SchemaServices::class => ['get', 'version'],
		Native\TablesServices::class => ['columnMapper', 'columnService', 'columnsHelper', 'contextService', 'isEnabledFor', 'permissionsService', 'rowMapper', 'rowService', 'tableMapper', 'tableService', 'version', 'viewMapper', 'viewNodeType', 'viewService'],
	];

	public function testEveryFacadeOperationIsOverriddenByAFinalScopeDecorator(): void {
		foreach (self::FACADES as $parent => [$decorator, $expected]) {
			$this->assertSame($expected, $this->operations($parent), 'Unclassified facade operation: ' . $parent);
			$reflection = new ReflectionClass($decorator);
			$this->assertTrue($reflection->isFinal(), $decorator);
			$this->assertTrue($reflection->isSubclassOf($parent), $decorator);
			foreach ($expected as $method) $this->assertSame($decorator, $reflection->getMethod($method)->getDeclaringClass()->getName());
		}
		foreach (self::INTERNAL as $class => $expected) $this->assertSame($expected, $this->operations($class), 'Unclassified native/internal operation: ' . $class);
	}

	public function testEveryPublishedToolAndItsTwentyFourEntrypointsAreConstructedWithScopedFacades(): void {
		$resolver = new ServiceResolver(Registrations::capture($this), function (string $class): object {
			$this->assertFalse(str_starts_with($class, 'OCA\\Mcp\\'), 'Never double an internal gate');
			return $this->createMock($class);
		});
		$this->assertCount(14, TablesToolCatalog::TOOLS);
		$entries = 0;
		foreach (TablesToolCatalog::TOOLS as $class) {
			$this->assertInstanceOf($class, $resolver->get($class));
			$this->assertTrue((new ReflectionClass($class))->hasMethod('execute'));
			$entries++;
			if (is_a($class, WriteTool::class, true)) {
				$this->assertTrue((new ReflectionClass($class))->hasMethod('preview'));
				$entries++;
			}
		}
		$this->assertSame(24, $entries);
		foreach (self::FACADES as $parent => [$decorator]) $this->assertInstanceOf($decorator, $resolver->get($parent));
		$this->assertInstanceOf(Native\TablesScopeResources::class, $resolver->get(NativeTables::class));
		$this->assertInstanceOf(Native\TablesObjectTables::class, $resolver->get(TablesObjectScope::class));
	}

	public function testNativeImportsStayInsideIntegrationAndAllResolverConsumersAreInventoried(): void {
		$root = dirname(__DIR__, 4) . '/lib/Modules/Tables';
		$consumers = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') continue;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			$source = file_get_contents($file->getPathname());
			if (!str_starts_with($relative, 'Integration/')) {
				foreach (token_get_all($source) as $token) {
					if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
					$this->assertStringNotContainsString('OCA\\Tables\\', $token[1], $relative);
					$this->assertStringNotContainsString('OCA\\\\Tables\\\\', $token[1], $relative);
				}
			}
			if (preg_match('/->(?:tableService|viewService|columnService|permissionsService|contextService|rowMapper|columnMapper|rowService|viewMapper|tableMapper|columnsHelper|viewNodeType)\s*\(/', $source)) $consumers[] = $relative;
		}
		sort($consumers);
		$this->assertSame([
			'Integration/NativeViewCandidates.php', 'Reading/ColumnLookup.php', 'Reading/RowReader.php',
			'Reading/TablesDiscovery.php', 'Reading/ViewsDiscovery.php', 'Writing/RelationWriteGate.php',
			'Writing/RowCurrentState.php', 'Writing/RowWriteColumns.php', 'Writing/RowWriter.php', 'Writing/ViewDefaultsGate.php',
		], $consumers, 'New raw reader/sink consumer needs a scope route and behavioral regression');
	}

	/** @param class-string $class Boundary class. @return list<string> Every public non-constructor operation. */
	private function operations(string $class): array {
		$names = [];
		foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if (!$method->isConstructor()) $names[] = $method->getName();
		}
		sort($names);
		return $names;
	}
}
