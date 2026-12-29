<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\{TableScope, TableReferences, TableScopeRefusal, TableScopeUnavailable};
use OCA\Mcp\Modules\Tables\Presentation\RelationMessages;

/** Decorates prepare/attempt/observation without moving scope decisions into the native gateway. */
final class ScopedSchemaGateway extends SchemaGateway {
	/** @param SchemaGateway $inner Existing native dispatch. @param TableScope $scope Policy. @param TableReferences $references Current parents. */
	public function __construct(private SchemaGateway $inner, private TableScope $scope, private TableReferences $references) {}
	/** @param SchemaAction $action Action. @param array<string,mixed> $args Arguments. @param string $uid Actor. @param string $profile API profile. @return array<string,mixed> Scoped preparation. */
	public function prepare(SchemaAction $action, array $args, string $uid, string $profile): array {
		SchemaScopeCalls::check(fn () => $this->admit($action, $args, $uid));
		return $this->inner->prepare($action, $args, $uid, $profile);
	}
	/** @param SchemaAction $action Action. @param array<string,mixed> $prepared Prepared state. @param string $uid Actor. @return int|null Native result. */
	public function apply(SchemaAction $action, array $prepared, string $uid): ?int {
		try { SchemaScopeCalls::check(fn () => $this->admit($action, $prepared['arguments'], $uid)); $this->admitRelation($prepared['relation'] ?? null, $uid); }
		catch (PolicyUnavailable $e) { throw new TableScopeUnavailable($e); }
		// Exceptions from the native call remain native-attempt uncertainty; never wrap them as pre-attempt refusals.
		return $this->inner->apply($action, $prepared, $uid);
	}
	/** @param SchemaAction $action Action. @param array<string,mixed> $prepared State. @param int|null $returned Native ID. @param string $uid Actor. @return array<string,mixed> Scoped readback. */
	public function observe(SchemaAction $action, array $prepared, ?int $returned, string $uid): array {
		SchemaScopeCalls::check(fn () => $this->admit($action, $prepared['arguments'], $uid));
		return $this->inner->observe($action, $prepared, $returned, $uid);
	}
	/** @param SchemaAction $action Action. @param array<string,mixed> $args Validated arguments. @param string $uid Actor. @return void */
	private function admit(SchemaAction $action, array $args, string $uid): void {
		$this->scope->restricted($uid);
		if ($action->name() === 'create_table') $this->scope->assertMayCreate($uid);
		if (isset($args['table_id'])) $this->references->require($uid, 'table', $args['table_id']);
		foreach (['column_id' => 'column', 'view_id' => 'view'] as $key => $kind) {
			if (isset($args[$key])) $this->references->require($uid, $kind, $args[$key]);
		}
		if (isset($args['node_type'], $args['node_id'])) $this->references->require($uid, $args['node_type'], $args['node_id']);
		foreach ($args['view_ids'] ?? [] as $id) $this->references->require($uid, 'view', $id);
	}
	/** @param array{target:array{type:string,id:int},label:array{id:int}}|null $relation Prepared relation. @param string $uid Actor. @return void @throws TableScopeRefusal The one refusal of a relation. */
	private function admitRelation(?array $relation, string $uid): void {
		if ($relation === null) return;
		if (!$this->references->allows($uid, $relation['target']['type'], $relation['target']['id'])
			|| !$this->references->allows($uid, 'column', $relation['label']['id'])) throw new TableScopeRefusal(RelationMessages::refused());
	}
}
