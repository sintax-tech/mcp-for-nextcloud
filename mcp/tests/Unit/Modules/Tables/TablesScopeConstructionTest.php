<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Reading as Read;
use OCA\Mcp\Modules\Tables\Writing as Write;
use OCA\Mcp\Modules\Tables\Integration as Native;
use OCA\Mcp\Tests\Architecture\Construction\{Registrations, ServiceResolver};
use PHPUnit\Framework\TestCase;

/** Effective nested pipelines cannot hide an unscoped collaborator behind an otherwise scoped container key. */
final class TablesScopeConstructionTest extends TestCase {
	public function testRowReaderUsesScopedColumnsInsideItsNativeReader(): void {
		$resolver = $this->resolver();
		$reader = $resolver->get(Read\RowReader::class);
		$this->assertInstanceOf(Read\ScopedRowReader::class, $reader);
		$inner = $this->dependency($reader, 'inner');
		$this->assertInstanceOf(Read\ScopedColumnLookup::class, $this->dependency($inner, 'columns'));
	}
	public function testTheActualWriteFlowUsesAllFourScopedPreflightBoundariesAndTheScopedSink(): void {
		$flow = $this->resolver()->get(Write\RowWriteFlow::class);
		$this->assertInstanceOf(Write\ScopedRowWriter::class, $this->dependency($flow, 'writer'));
		$preflight = $this->dependency($flow, 'preflight');
		foreach (['columns' => Write\ScopedRowWriteColumns::class, 'relations' => Write\ScopedRelationWriteGate::class,
			'defaults' => Write\ScopedViewDefaultsGate::class, 'current' => Write\ScopedRowCurrentState::class] as $field => $expected) {
			$this->assertInstanceOf($expected, $this->dependency($preflight, $field), $field);
		}
	}
	public function testEveryTypedSchemaActionUsesTheScopedReaderAndTheFlowUsesTheScopedGateway(): void {
		$resolver = $this->resolver();
		$this->assertInstanceOf(Native\ScopedSchemaGateway::class, $this->dependency($resolver->get(Write\SchemaFlow::class), 'gateway'));
		foreach ([Native\CreateTableAction::class, Native\UpdateTableAction::class, Native\CreateColumnAction::class,
			Native\UpdateColumnAction::class, Native\CreateViewAction::class, Native\UpdateViewAction::class,
			Native\ShareNodeAction::class, Native\UnshareNodeAction::class] as $class) {
			$action = $resolver->get($class);
			$this->assertInstanceOf(Native\ScopedSchemaTargetReader::class, $this->dependency($this->dependency($action, 'preparation'), 'reader'));
			$this->assertInstanceOf(Native\ScopedSchemaTargetReader::class, $this->dependency($this->dependency($action, 'observation'), 'reader'));
		}
	}
	/** @return ServiceResolver Real internal services and factories, with external SDK interfaces doubled only. */
	private function resolver(): ServiceResolver {
		return new ServiceResolver(Registrations::capture($this), function (string $class): object {
			$this->assertFalse(str_starts_with($class, 'OCA\\Mcp\\'));
			return $this->createMock($class);
		});
	}
	/** @param object $owner Constructed work object. @param string $field Constructor dependency. @return object Actual injected collaborator. */
	private function dependency(object $owner, string $field): object { return (new \ReflectionProperty($owner, $field))->getValue($owner); }
}
