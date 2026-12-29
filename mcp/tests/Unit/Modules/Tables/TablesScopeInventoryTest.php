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
		Read\TablesDiscovery::class => [Read\ScopedTablesDiscovery::class, ['readsRows', 'tables']],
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
		Native\SchemaTargetReader::class => [Native\ScopedSchemaTargetReader::class, ['columns', 'shares', 'target', 'written']],
	];
	/** Static predicates over supplied metadata; no actor, lookup or tool operation enters through them. */
	private const PREDICATES = [
		Write\RowWriteColumns::class => ['federated'],
		Write\ViewDefaultsGate::class => ['isRawEffect'],
	];
	/** Lower-level operations reachable only through the decorated facades and typed schema Actions. */
	private const INTERNAL = [
		Native\ApplicationNative::class => ['audience', 'checkIcon', 'itemMetadata', 'list', 'managesApplication', 'managesItem', 'read', 'readsItem', 'write'],
		Native\SchemaNativeWriter::class => ['createColumn', 'createTable', 'createView', 'shareNode', 'unshareNode', 'updateColumn', 'updateTable', 'updateView'],
		Native\SchemaPreparation::class => ['base', 'column', 'revocation', 'sharing', 'view'],
		Native\SchemaObservation::class => ['columnCreated', 'node', 'revocation', 'sharing', 'unchanged'],
		Native\SchemaServices::class => ['get', 'nodeType', 'version'],
		Native\RowRemover::class => ['remove'],
		Native\ViewRemover::class => ['remove'],
		Native\RowCounter::class => ['count'],
		Native\RowFingerprint::class => ['of'],
		Native\NodeAudience::class => ['directShares', 'of', 'recipients', 'table', 'visibleApplications'],
		Native\NodeShareAccess::class => ['afterSelfReduction', 'list', 'managed'],
		Native\ColumnReferences::class => ['reads', 'resolve'],
		Native\ViewRelationUse::class => ['of'],
		Read\RelationTargets::class => ['describe', 'readable'],
		Native\SavedViewFilter::class => ['of'],
		Native\ViewDefinition::class => ['read'],
		Native\ViewDependents::class => ['access', 'applications'],
		Native\ScopeNativeServices::class => ['get'],
		Native\NativeTableParents::class => ['tableOf'],
		Native\NativeViewCandidates::class => ['views'],
		Native\TableQueryScope::class => ['columns', 'rows', 'view'],
		Native\TableSortRules::class => ['read'],
		Native\TablesScopeResources::class => ['candidates', 'inaccessible', 'named'],
		Native\TablesObjectTables::class => ['allows'],
		Native\TablesServices::class => ['columnMapper', 'columnService', 'columnsHelper', 'contextService', 'isEnabledFor', 'permissionsService', 'rowMapper', 'rowService', 'tableMapper', 'tableService', 'version', 'viewMapper', 'viewNodeType', 'viewService'],
	];

	public function testEveryFacadeOperationIsOverriddenByAFinalScopeDecorator(): void {
		foreach (self::FACADES as $parent => [$decorator, $expected]) {
			$predicates = self::PREDICATES[$parent] ?? [];
			$classified = [...$expected, ...$predicates]; sort($classified);
			$this->assertSame($classified, $this->operations($parent), 'Unclassified facade operation: ' . $parent);
			foreach ($predicates as $method) {
				$predicate = new \ReflectionMethod($parent, $method);
				$this->assertTrue($predicate->isStatic());
				$this->assertSame('bool', $predicate->getReturnType()?->getName());
			}
			$reflection = new ReflectionClass($decorator);
			$this->assertTrue($reflection->isFinal(), $decorator);
			$this->assertTrue($reflection->isSubclassOf($parent), $decorator);
			foreach ($expected as $method) $this->assertSame($decorator, $reflection->getMethod($method)->getDeclaringClass()->getName());
		}
		foreach (self::INTERNAL as $class => $expected) $this->assertSame($expected, $this->operations($class), 'Unclassified native/internal operation: ' . $class);
	}

	public function testEveryPublishedToolAndTheirEntrypointsAreConstructedWithScopedFacades(): void {
		$resolver = new ServiceResolver(Registrations::capture($this), function (string $class): object {
			$this->assertFalse(str_starts_with($class, 'OCA\\Mcp\\'), 'Never double an internal gate');
			return $this->createMock($class);
		});
		$this->assertCount(26, TablesToolCatalog::TOOLS);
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
		$this->assertSame(44, $entries);
		foreach (self::FACADES as $parent => [$decorator]) $this->assertInstanceOf($decorator, $resolver->get($parent));
		$source = $resolver->get(NativeTables::class);
		$this->assertInstanceOf(Native\TablesScopeResources::class, $source);
		$this->assertSame(Read\TablesDiscovery::class, (new \ReflectionProperty($source, 'tables'))->getValue($source)::class, 'Management must not inherit MCP scope');
		$adminViews = (new \ReflectionProperty($source, 'views'))->getValue($source);
		$this->assertInstanceOf(Native\NativeViewCandidates::class, $adminViews);
		$this->assertTrue((new \ReflectionProperty($adminViews, 'includeCreateOnly'))->getValue($adminViews));
		$toolViews = $resolver->get(\OCA\Mcp\Modules\Tables\Checking\ViewCandidates::class);
		$this->assertFalse((new \ReflectionProperty($toolViews, 'includeCreateOnly'))->getValue($toolViews), 'Create-only source is admin-only');
		$this->assertInstanceOf(Native\TablesObjectTables::class, $resolver->get(TablesObjectScope::class));
		$parameters = (new ReflectionClass(\OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator::class))->getConstructor()->getParameters();
		$tables = array_values(array_filter($parameters, static fn ($p): bool => $p->getType()?->getName() === NativeTables::class));
		$this->assertCount(1, $tables);
		$this->assertFalse($tables[0]->allowsNull());
		$this->assertFalse($tables[0]->isDefaultValueAvailable());
	}

	public function testNativeImportsStayInsideIntegrationAndAllResolverConsumersAreInventoried(): void {
		$root = dirname(__DIR__, 4) . '/lib/Modules/Tables';
		$consumers = []; $nativeReferences = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') continue;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			$source = file_get_contents($file->getPathname());
			foreach (token_get_all($source) as $token) {
				if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
				$nativeName = str_replace('\\\\', '\\', $token[1]);
				if (!str_contains($nativeName, 'OCA\\Tables\\')) continue;
				$this->assertStringStartsWith('Integration/', $relative, 'Native reference outside Integration');
				$nativeReferences[$relative] = true;
			}
			if (preg_match('/->(?:tableService|viewService|columnService|permissionsService|contextService|rowMapper|columnMapper|rowService|viewMapper|tableMapper|columnsHelper|viewNodeType)\s*\(/', $source)) $consumers[] = $relative;
		}
		$nativeFiles = array_keys($nativeReferences); sort($nativeFiles);
		$this->assertSame([
			'Integration/ApplicationApi.php', 'Integration/CsvText.php', 'Integration/DeletionApiShape.php', 'Integration/ImportApiShape.php', 'Integration/ImportCellValue.php', 'Integration/ImportSources.php', 'Integration/RelationApiShape.php', 'Integration/RowBatchReader.php', 'Integration/SchemaApiShape.php', 'Integration/SchemaColumnInput.php', 'Integration/SchemaNativeWriter.php',
			'Integration/SchemaServices.php', 'Integration/SchemaViewInput.php', 'Integration/SchemaViewShape.php',
			'Integration/ScopeNativeServices.php', 'Integration/ShareAccessApi.php', 'Integration/SheetImporter.php', 'Integration/SheetReader.php', 'Integration/TablesCalls.php', 'Integration/TablesServices.php', 'Integration/TablesWriteCapabilities.php',
		], $nativeFiles, 'New native API boundary must be added to the scope inventory');
		sort($consumers);
		$this->assertSame([
			'Integration/ApplicationNative.php', 'Integration/ImportValues.php', 'Integration/NativeActivityLink.php', 'Integration/NativeViewCandidates.php', 'Integration/RowBatchReader.php', 'Integration/RowCounter.php', 'Integration/RowFingerprint.php',
			'Integration/RowRemover.php', 'Integration/ViewDependents.php', 'Reading/ColumnLookup.php', 'Reading/RelationTargets.php', 'Reading/RowReader.php',
			'Reading/TablesDiscovery.php', 'Reading/ViewsDiscovery.php', 'Writing/RelationWriteGate.php',
			'Writing/RowCurrentState.php', 'Writing/RowWriteColumns.php', 'Writing/RowWriter.php', 'Writing/ViewDefaultsGate.php',
		], $consumers, 'New raw reader/sink consumer needs a scope route and behavioral regression');
	}

	public function testNoOtherModuleOrCommonLayerNamesANativeTablesClass(): void {
		$root = dirname(__DIR__, 4) . '/lib';
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') continue;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
				if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
				if (str_contains(str_replace('\\\\', '\\', $token[1]), 'OCA\\Tables\\')) {
					$this->assertStringStartsWith('Modules/Tables/Integration/', $relative);
				}
			}
		}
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
