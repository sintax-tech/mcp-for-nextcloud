<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Checking\{TableReferences, TableScopeRefusal};
use OCA\Mcp\Modules\Tables\Presentation\RelationMessages;

/** All schema metadata, membership and recipients are admitted before the native boundary. */
final class ScopedSchemaTargetReader extends SchemaTargetReader {
	/** @param SchemaTargetReader $inner Existing native manage/read checks. @param TableReferences $references Scope. @param TableQueryScope $queries Rule/column references. */
	public function __construct(private SchemaTargetReader $inner, private TableReferences $references, private TableQueryScope $queries) {}
	/** @param string $kind table/view/column. @param int $id ID. @param string $uid Actor. @param int|null $parent Expected table. @return object Authorized native entity. */
	public function target(string $kind, int $id, string $uid, ?int $parent = null): object {
		SchemaScopeCalls::check(fn () => $this->references->require($uid, $kind, $id));
		if ($parent !== null) SchemaScopeCalls::check(fn () => $this->references->require($uid, 'table', $parent));
		$node = $this->inner->target($kind, $id, $uid, $parent);
		if (!$this->references->restricted($uid)) return $node;
		// Its table was admitted above, so what is left is the target of a relation: the refusal its creation gives.
		if ($kind === 'column' && !$this->references->allowsColumn($uid, (array)$node->jsonSerialize())) throw new TableScopeRefusal(RelationMessages::refused());
		if ($kind === 'view') {
			SchemaScopeCalls::check(fn () => $this->queries->view($uid, $id));
			SchemaScopeCalls::check(fn () => $this->queries->columns($uid, (array)$node->getColumnIds()));
		}
		return $node;
	}
	/** @param int $id Column. @param string $uid Actor. @param int $parent Expected table. @return object Column of an admitted table, even when its relation now leaves the scope. */
	public function written(int $id, string $uid, int $parent): object {
		SchemaScopeCalls::check(fn () => $this->references->require($uid, 'column', $id));
		SchemaScopeCalls::check(fn () => $this->references->require($uid, 'table', $parent));
		return $this->inner->written($id, $uid, $parent);
	}
	/** @param int $tableId Parent. @param string $uid Actor. @param object|null $view Optional managed view. @return array<int,array<string,mixed>> Complete admitted schema; never silently change a preservation plan. */
	public function columns(int $tableId, string $uid, ?object $view = null): array {
		SchemaScopeCalls::check(fn () => $this->references->require($uid, 'table', $tableId));
		if ($view !== null) $view = $this->target('view', $view->getId(), $uid, $tableId);
		$columns = $this->inner->columns($tableId, $uid, $view);
		foreach ($columns as $column) SchemaScopeCalls::check(fn () => $this->references->requireColumn($uid, $column));
		return $columns;
	}
	/** @param string $type table/view. @param int $id Native ID. @param string $uid Actor. @return list<array<string,mixed>> Admitted recipients only. */
	public function shares(string $type, int $id, string $uid): array {
		$this->target($type, $id, $uid);
		return $this->inner->shares($type, $id, $uid);
	}
}
