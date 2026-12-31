<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\{ColumnReferences, NodeAudience, SchemaColumnInput, SchemaPreparation, SchemaServices, SchemaSharePolicy, SchemaTargetReader, TableMetadataServices, TableQueryScope, TablesServices, TablesWriteCapabilities, ViewRelationUse};
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Sharing\ShareChanges;
use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, ScopedRelationWriteGate, UsergroupWhitelist};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Share\IManager;
use OCP\{IUserManager, IGroupManager};
use PHPUnit\Framework\TestCase;

/** Actual authorization/preparation collaborators over explicit native state and services. */
final class SchemaPreparationScene {
	/** @var array<string,array<int,SchemaNativeEntity>> Native mapper contents. */
	public array $entities = [];
	/** @var array<string,bool> Per-resource read. */
	public array $read = [];
	/** @var array<string,bool> Per-resource manage. */
	public array $manage = [];
	/** @var bool Native sharing switch. */
	public bool $disabled = false;
	/** @var bool Whether Tables checks relation targets itself. */
	public bool $relations = true;
	/** @var list<int> Applications that have any of the nodes. */
	public array $applications = [];
	/** @var list<array<string,mixed>> Native shares of every node. */
	public array $shares = [['id' => 9, 'nodeId' => 1, 'nodeType' => 'table', 'receiver' => 'bob', 'receiverType' => 'user', 'permissionRead' => true]];
	/** @var object|null Native ColumnService that records writes, when a test follows one. */
	public ?object $columnService = null;
	/** @var array<int,SchemaNativeEntity> Columns the mapper of ColumnService already read, as its cache keeps them. */
	public array $columnState = [];
	/** @var bool Whether the columns of all tables can be read together. */
	public bool $columnsReadable = true;
	/** @var int Reads of the columns of many tables. */
	public int $columnScans = 0;
	/** @var RelationWriteGate Real check of a relation target over this native state. */
	public RelationWriteGate $gate;
	/** @var TableReferences|null Scope of the account, when it is restricted. */
	public ?TableReferences $scoped = null;
	/** @var SchemaServices Native service boundary. */
	public SchemaServices $services;
	/** @var SchemaPreparation Real preparation under test. */
	public SchemaPreparation $preparation;
	/**
	 * @param TestCase $test Mock owner.
	 */
	public function __construct(private TestCase $test) {
		$mock = new \ReflectionMethod($test, 'createMock');
		$fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/tables/schema-api.json'), true, 512, JSON_THROW_ON_ERROR);
		foreach ($fixture['factorySources']['2.3.2'] as $source) {
			// This test process only loads the current family; the other families run isolated.
			if (preg_match('/namespace ([^;]+);.*?(?:class|enum) (\w+)/s', $source, $match) && class_exists($match[1] . '\\' . $match[2], false)) continue;
			eval(substr($source, 5));
		}
		$this->entities = [
			'table' => [1 => new SchemaNativeEntity(['id' => 1, 'title' => 'Table', 'ownership' => 'bob'])],
			'column' => [2 => new SchemaNativeEntity(['id' => 2, 'tableId' => 1, 'title' => 'Column', 'type' => 'text', 'subtype' => 'line'])],
			'view' => [3 => new SchemaNativeEntity(['id' => 3, 'tableId' => 1, 'title' => 'View', 'columnSettings' => [], 'filter' => [], 'sort' => []]),
				4 => new SchemaNativeEntity(['id' => 4, 'tableId' => 99, 'title' => 'Foreign'])],
		];
		$this->services = $mock->invoke($test, SchemaServices::class);
		$this->services->method('version')->willReturn('2.3.2');
		$this->services->method('get')->willReturnCallback(function (string $name): object {
			if ($name === 'permissions') return $this;
			if ($name === 'validator') { $class = 'OCA\\Tables\\Validation\\ColumnDtoValidator'; return new $class(); }
			if ($name === 'shares') return new class($this) {
				/** @param SchemaPreparationScene $scene State. */
				public function __construct(private SchemaPreparationScene $scene) {}
				/** @return array Native authorized shares. */
				public function findAll(): array { return array_map(static fn (array $share): SchemaNativeEntity => new SchemaNativeEntity($share), $this->scene->shares); }
			};
			if ($name === 'columnState') return new class($this) {
				/** @param SchemaPreparationScene $scene State. */
				public function __construct(private SchemaPreparationScene $scene) {}
				/** @param int $id Column. @return SchemaNativeEntity The entity ColumnService changes, read once. */
				public function find(int $id): SchemaNativeEntity { return $this->scene->columnState[$id] ??= clone ($this->scene->entities['column'][$id] ?? throw new ToolFailure(CommonMessages::notFound())); }
			};
			if ($name === 'columns' && $this->columnService !== null) return $this->columnService;
			return new class($this, $name === 'columns' ? 'column' : str_replace('Mapper', '', $name)) {
				/** @param SchemaPreparationScene $scene State. @param string $kind Entity kind. */
				public function __construct(private SchemaPreparationScene $scene, private string $kind) {}
				/** @param int $id Identifier. @return object Native entity or the common absent response. */
				public function find(int $id): object { return $this->scene->entities[$this->kind][$id] ?? throw new ToolFailure(CommonMessages::notFound()); }
				/** @param object $view Authorized view. @return array Native columns available through it; the relation of another table is never one of them. */
				public function findAllByManagedView(object $view): array {
					return array_values(array_filter($this->scene->entities['column'], static fn (object $column): bool => $column->getType() !== 'relation' || $column->getTableId() === $view->getTableId()));
				}
				/** @param int $tableId Table. @return array Native columns. */
				public function findAllByTable(int $tableId): array { return array_values(array_filter($this->scene->entities['column'], static fn (SchemaNativeEntity $column): bool => $column->getTableId() === $tableId)); }
				/** @param int|null $tableId Table of the views, null for the tables of everyone. @return array Native nodes. */
				public function findAll(?int $tableId = null): array { return $tableId === null ? array_values($this->scene->entities[$this->kind]) : array_values(array_filter($this->scene->entities['view'], static fn (SchemaNativeEntity $view): bool => $view->getTableId() === $tableId)); }
				/** @param string|null $term Title. @param string|null $userId Account. @param int|null $limit Most tables. @return array Native tables of everyone, in no order. */
				public function search(?string $term = null, ?string $userId = null, ?int $limit = null): array {
					if ($term !== null || $userId !== null) throw new \LogicException('Only the search of every table is expected');
					return array_slice(array_reverse(array_values($this->scene->entities[$this->kind])), 0, $limit);
				}
				/** @param list<int> $ids Tables. @return array Native columns of all of them. */
				public function findAllByTableIds(array $ids): array {
					$this->scene->columnScans++;
					if (!$this->scene->columnsReadable) throw new \RuntimeException('unavailable');
					return array_values(array_filter($this->scene->entities['column'], static fn (object $column): bool => in_array($column->getTableId(), $ids, true)));
				}
				/** @return list<int> Places of a node in applications. */
				public function getRelIdsForNode(): array { return $this->scene->applications; }
			};
		});
		$shares = $mock->invoke($test, IManager::class);
		$shares->method('sharingDisabledForUser')->willReturnCallback(fn (): bool => $this->disabled);
		$shares->method('allowGroupSharing')->willReturn(true);
		$users = $mock->invoke($test, IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$groups = $mock->invoke($test, IGroupManager::class);
		$columns = new SchemaColumnInput($this->services, $mock->invoke($test, UsergroupWhitelist::class));
		$this->preparation = new SchemaPreparation($this->services, new SchemaTargetReader($this->services), $columns, new SchemaSharePolicy($shares, $users, $groups), new ShareChanges(), $this->references($mock), new ViewRelationUse($this->services));
	}
	/** @param \ReflectionMethod $mock Mock factory. @return ColumnReferences Real relation and name checks over this native state. */
	private function references(\ReflectionMethod $mock): ColumnReferences {
		$tables = $mock->invoke($this->test, TablesServices::class);
		$tables->method('permissionsService')->willReturn($this);
		foreach (['columnMapper', 'tableMapper', 'viewMapper'] as $mapper) $tables->method($mapper)->willReturnCallback(fn (string $uid): object => $this->services->get($mapper, $uid));
		$capabilities = $mock->invoke($this->test, TablesWriteCapabilities::class);
		$capabilities->method('supports')->with(TablesWriteCapabilities::RELATION)->willReturnCallback(fn (): bool => $this->relations);
		$metadata = $mock->invoke($this->test, TableMetadataServices::class);
		$gate = $mock->invoke($this->test, RelationWriteGate::class);
		$gate->method('check')->willReturnCallback(function (array $column, string $uid, string $version) use ($tables, $metadata): array {
			$native = new RelationWriteGate($tables);
			return ($this->scoped === null ? $native : new ScopedRelationWriteGate($native, $this->scoped, new TableQueryScope($this->scoped, $metadata)))->check($column, $uid, $version);
		});
		$this->gate = $gate;
		return new ColumnReferences($this->services, $gate, new NodeAudience($this->services), $capabilities);
	}
	/** @param string $action Tool suffix. @param array $args Intent. @param string $uid Caller. @param string $profile API. @return array Real preparation through the typed action. */
	public function prepare(string $action, array $args, string $uid, string $profile): array {
		return SchemaActionFixture::of($this->test, $action, $this->preparation)->prepare($args, $uid, $profile);
	}

	/** @param string $uid Caller. @param bool $cli Native flag. @return void */
	public function preCheckUserId(string $uid, bool $cli): void {}
	/** @param int $id Node. @param string $type table or view. @param string $uid Caller. @return bool */
	public function canReadRowsByElementId(int $id, string $type, string $uid): bool { return isset($this->entities[$type][$id]) && ($this->read[$type . ':' . $id] ?? true); }
	/** @param int $id Parent. @param string $uid Caller. @return bool */
	public function canReadColumnsByTableId(int $id, string $uid): bool { return $this->read['table:' . $id] ?? true; }
	/** @param int $id Parent. @param string $uid Caller. @return bool */
	public function canManageTableById(int $id, string $uid): bool { return $this->manage['table:' . $id] ?? true; }
	/** @param object $view Node. @param string $uid Caller. @return bool */
	public function canAccessView(object $view, string $uid): bool { return $this->read['view:' . $view->getId()] ?? true; }
	/** @param object $view Node. @param string $uid Caller. @return bool */
	public function canManageView(object $view, string $uid): bool { return $this->manage['view:' . $view->getId()] ?? true; }
}
