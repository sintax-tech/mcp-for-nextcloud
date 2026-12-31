<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\TablesAvailability;
use OCA\Mcp\Access\ResourceScope\NativeTables;
use OCA\Mcp\Access\ResourceScope\TablesObjectScope;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences, TableScope, ViewCandidates};
use OCA\Mcp\Modules\Tables\Creation as Create;
use OCA\Mcp\Modules\Tables\Importing as Import;
use OCA\Mcp\Modules\Tables\Integration as Native;
use OCA\Mcp\Modules\Tables\Reading as Read;
use OCA\Mcp\Modules\Tables\Writing as Write;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Scoped tool pipelines and independent native admin metadata; every optional service remains lazy. */
final class TablesRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(\OCA\Mcp\Mcp\Activity\TablesActivityLink::class,
			static fn (ContainerInterface $c): \OCA\Mcp\Mcp\Activity\TablesActivityLink => $c->get(\OCA\Mcp\Modules\Tables\Integration\NativeActivityLink::class));
		$context->registerService(TablesAvailability::class, static fn (ContainerInterface $c): TablesAvailability => $c->get(Native\TablesWriteCapabilities::class));
		$context->registerService(Native\TableMetadataServices::class, static fn (ContainerInterface $c): Native\TableMetadataServices => $c->get(Native\ScopeNativeServices::class));
		$context->registerService(TableParents::class, static fn (ContainerInterface $c): TableParents => $c->get(Native\NativeTableParents::class));
		$context->registerService(ViewCandidates::class, static fn (ContainerInterface $c): ViewCandidates => new Native\NativeViewCandidates(
			$c->get(Native\TablesServices::class), $c->get(Native\TableMetadataServices::class), false,
		));
		// Admin enumeration must ignore the target's MCP grants/scope. Create-only view parents are admin-only.
		$context->registerService(NativeTables::class, static fn (ContainerInterface $c): NativeTables => new Native\TablesScopeResources(
			new Read\TablesDiscovery($c->get(Native\TablesServices::class)),
			new Native\NativeViewCandidates($c->get(Native\TablesServices::class), $c->get(Native\TableMetadataServices::class), true),
		));
		$context->registerService(TablesObjectScope::class, static fn (ContainerInterface $c): TablesObjectScope => $c->get(Native\TablesObjectTables::class));
		$context->registerService(Read\TablesDiscovery::class, static fn (ContainerInterface $c): Read\TablesDiscovery => new Read\ScopedTablesDiscovery(
			new Read\TablesDiscovery($c->get(Native\TablesServices::class)), $c->get(TableScope::class),
		));
		$context->registerService(Read\ViewsDiscovery::class, static fn (ContainerInterface $c): Read\ViewsDiscovery => new Read\ScopedViewsDiscovery(
			new Read\ViewsDiscovery($c->get(Native\TablesServices::class)), $c->get(ViewCandidates::class), $c->get(TableScope::class),
		));
		$context->registerService(Read\ColumnLookup::class, static fn (ContainerInterface $c): Read\ColumnLookup => new Read\ScopedColumnLookup(
			new Read\ColumnLookup($c->get(Native\TablesServices::class)), $c->get(TableReferences::class),
		));
		$context->registerService(Read\RowReader::class, static fn (ContainerInterface $c): Read\RowReader => new Read\ScopedRowReader(
			new Read\RowReader($c->get(Native\TablesServices::class), $c->get(Read\ColumnLookup::class), $c->get(TablesSessionGuard::class), $c->get(PlanState::class)),
			$c->get(Native\TableQueryScope::class),
		));
		$context->registerService(Read\DiscoveryShapes::class, static fn (ContainerInterface $c): Read\DiscoveryShapes => new Read\ScopedDiscoveryShapes(
			new Read\DiscoveryShapes($c->get(TablesLinks::class)), $c->get(GrantPolicy::class), $c->get(Read\ColumnLookup::class),
		));
		$context->registerService(Write\RowWriteColumns::class, static fn (ContainerInterface $c): Write\RowWriteColumns => self::columns($c, $c->get(Native\TablesServices::class)));
		$context->registerService(Write\RowCurrentState::class, static fn (ContainerInterface $c): Write\RowCurrentState => new Write\ScopedRowCurrentState(
			new Write\RowCurrentState($c->get(Native\TablesServices::class), $c->get(TablesSessionGuard::class)), $c->get(TableReferences::class), $c->get(Native\TableQueryScope::class),
		));
		$context->registerService(Write\RowWriter::class, static fn (ContainerInterface $c): Write\RowWriter => new Write\ScopedRowWriter(
			new Write\RowWriter($c->get(Native\TablesServices::class), $c->get(TablesSessionGuard::class)), $c->get(TableReferences::class), $c->get(Native\TableQueryScope::class),
		));
		$context->registerService(Write\RelationWriteGate::class, static fn (ContainerInterface $c): Write\RelationWriteGate => self::relations($c, $c->get(Native\TablesServices::class)));
		$context->registerService(Write\ViewDefaultsGate::class, static fn (ContainerInterface $c): Write\ViewDefaultsGate => self::defaults($c, $c->get(Native\TablesServices::class)));
		// A list of rows is checked again before each write, so its readers must not remember what an earlier row saw.
		$context->registerService(Native\RowBatchReader::class, static fn (ContainerInterface $c): Native\RowBatchReader => new Native\RowBatchReader($c->get(Native\FreshTablesServices::class)));
		$context->registerService(Create\CreateRowsCheck::class, static function (ContainerInterface $c): Create\CreateRowsCheck {
			$fresh = $c->get(Native\FreshTablesServices::class);
			return new Create\CreateRowsCheck(new Write\RowWritePreflight($c->get(TablesSessionGuard::class), self::columns($c, $fresh),
				$c->get(Write\CellValueDomain::class), self::relations($c, $fresh), self::defaults($c, $fresh), $c->get(Write\RowCurrentState::class)),
				$c->get(Write\RowWritePlan::class), $c->get(Native\RowBatchReader::class));
		});
		// The plan of an import is built again right before it, so it must not remember what the first look saw.
		$context->registerService(Import\ImportPlan::class, static function (ContainerInterface $c): Import\ImportPlan {
			$fresh = $c->get(Native\FreshTablesServices::class);
			$targets = new Import\ImportTargets($c->get(TablesSessionGuard::class), self::columns($c, $fresh), $c->get(Native\RowBatchReader::class),
				$c->get(Native\NodeAudience::class), $c->get(Import\ImportRuns::class), $c->get(Native\SchemaServices::class));
			return new Import\ImportPlan($c->get(AttachmentFiles::class), $c->get(Native\SheetReader::class), $targets, self::relations($c, $fresh),
				new Native\ImportValues($fresh), $c->get(TablesLinks::class), $c->get(PlanState::class));
		});
		$context->registerService(Native\SchemaGateway::class, static fn (ContainerInterface $c): Native\SchemaGateway => new Native\ScopedSchemaGateway(
			new Native\SchemaGateway(), $c->get(TableScope::class), $c->get(TableReferences::class),
		));
		$context->registerService(Native\SchemaObservation::class, static fn (ContainerInterface $c): Native\SchemaObservation => new Native\SchemaObservation(
			$c->get(Native\SchemaTargetReader::class), self::relations($c, $c->get(Native\FreshTablesServices::class)),
		));
		$context->registerService(Native\SchemaTargetReader::class, static fn (ContainerInterface $c): Native\SchemaTargetReader => new Native\ScopedSchemaTargetReader(
			new Native\SchemaTargetReader($c->get(Native\SchemaServices::class)), $c->get(TableReferences::class), $c->get(Native\TableQueryScope::class),
		));
	}
	/** {@inheritDoc} */
	public function probes(): array { return [Native\TablesWriteCapabilities::class]; }

	/** @param ContainerInterface $c app container @param Native\TablesServices $services readers to use @return Write\RowWriteColumns write target within the scope */
	private static function columns(ContainerInterface $c, Native\TablesServices $services): Write\RowWriteColumns {
		return new Write\ScopedRowWriteColumns(new Write\RowWriteColumns($services), $c->get(TableReferences::class));
	}

	/** @param ContainerInterface $c app container @param Native\TablesServices $services readers to use @return Write\RelationWriteGate relation targets within the scope */
	private static function relations(ContainerInterface $c, Native\TablesServices $services): Write\RelationWriteGate {
		return new Write\ScopedRelationWriteGate(new Write\RelationWriteGate($services), $c->get(TableReferences::class), $c->get(Native\TableQueryScope::class));
	}

	/** @param ContainerInterface $c app container @param Native\TablesServices $services readers to use @return Write\ViewDefaultsGate hidden view values within the scope */
	private static function defaults(ContainerInterface $c, Native\TablesServices $services): Write\ViewDefaultsGate {
		return new Write\ScopedViewDefaultsGate(new Write\ViewDefaultsGate($services), $c->get(TableReferences::class), $c->get(Native\TableQueryScope::class));
	}
}
