<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, SchemaReceiptComparison, SchemaTargetChanged};
use OCA\Mcp\Modules\Tables\Presentation\SchemaViewSnapshot;
use OCA\Mcp\Modules\Tables\Presentation\{SchemaSnapshot, SchemaMessages};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Fresh authorized readback only; no native mutations or retries. */
class SchemaObservation {
	/** @param SchemaTargetReader $reader Uncached native metadata boundary. @param RelationWriteGate $gate Uncached check of what a relation points to now. */
	public function __construct(private SchemaTargetReader $reader, private RelationWriteGate $gate) {}
	/**
	 * @param array<string,mixed> $p Prepared node.
	 * @param int|null $id Native target ID.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Fresh authorized metadata.
	 */
	public function node(array $p, ?int $id, string $uid): array {
		$a = $p['arguments'];
		if ($id === null) throw new ToolFailure(SchemaMessages::uncertain());
		$node = $p['kind'] === 'column' ? $this->reader->written($id, $uid, $a['table_id'])
			: $this->reader->target($p['kind'], $id, $uid, $p['kind'] === 'view' ? $a['table_id'] : null);
		$native = SchemaNativeSnapshot::of($node);
		$observed = SchemaSnapshot::of($native, $p['kind'], isset($p['changes']['technicalName']));
		return $p['kind'] === 'column' && ($observed['type'] ?? '') === 'relation' ? $this->relation($observed, $native, $p, $uid) : $observed;
	}
	/**
	 * What may be shown is decided for the relation just read, not for the one of the plan.
	 *
	 * @param array<string,mixed> $observed Snapshot of the column.
	 * @param array<string,mixed> $native Column as Tables has it now.
	 * @param array<string,mixed> $p Prepared column.
	 * @param string $uid Caller.
	 * @return array<string,mixed> The snapshot, without the IDs the user cannot read, and whether the relation is another one.
	 */
	private function relation(array $observed, array $native, array $p, string $uid): array {
		$changed = !SchemaReceiptComparison::same($p['expectedRelation'], SchemaSnapshot::relation($observed));
		if (!ColumnReferences::reads($this->gate, $native, $uid, $p['version'])) $observed = SchemaSnapshot::withoutRelation($observed);
		return $observed + ($changed ? ['relationChanged' => true] : []);
	}
	/**
	 * Tables has no conditional update and writes the whole column again, so the snapshot of the plan is compared right before.
	 *
	 * @param array<string,mixed> $p Prepared column.
	 * @param string $uid Caller.
	 * @return void
	 * @throws SchemaTargetChanged When the column is no longer the one of the plan, or can no longer be read.
	 */
	public function unchanged(array $p, string $uid): void {
		try {
			$now = SchemaNativeSnapshot::of($this->reader->target($p['kind'], $p['id'], $uid, $p['arguments']['table_id']));
			if (json_encode($now, JSON_THROW_ON_ERROR) === json_encode($p['preserved'], JSON_THROW_ON_ERROR)) return;
		} catch (\Throwable $e) {
			throw new SchemaTargetChanged(previous: $e);
		}
		throw new SchemaTargetChanged();
	}
	/**
	 * @param array<string,mixed> $p New column intent.
	 * @param int|null $id Native new ID.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Column plus view-membership verification.
	 */
	public function columnCreated(array $p, ?int $id, string $uid): array {
		$a = $p['arguments'];
		$observed = $this->node($p, $id, $uid);
		if (($a['view_ids'] ?? []) !== []) {
			$observed['views'] = [];
			$observed['viewsVerified'] = true;
			foreach ($a['view_ids'] as $viewId) {
				$view = $this->reader->target('view', $viewId, $uid, $a['table_id']);
				$observed['views'][$viewId] = SchemaSnapshot::of((array)$view->jsonSerialize(), 'view');
				$expected = $p['views'][$viewId]['columnSettings'] ?? [];
				$orders = array_column($expected, 'order');
				$expected[] = ['columnId' => $id, 'order' => $orders === [] ? 0 : max($orders) + 1, 'readonly' => false, 'mandatory' => false];
				$observed['viewsVerified'] = $observed['viewsVerified'] && in_array($id, $view->getColumnIds(), true)
					&& SchemaReceiptComparison::same($expected, $observed['views'][$viewId]['columnSettings'] ?? null)
					&& SchemaViewSnapshot::preserved($p['views'][$viewId], $observed['views'][$viewId]);
			}
		}
		return $observed;
	}
	/**
	 * @param array<string,mixed> $p Share intent.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Fresh share.
	 */
	public function sharing(array $p, string $uid): array { return $this->shares($p, $uid, false); }
	/**
	 * @param array<string,mixed> $p Revocation intent.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Empty only when the share is gone.
	 */
	public function revocation(array $p, string $uid): array { return $this->shares($p, $uid, true); }
	/**
	 * @param array<string,mixed> $p Authorized intent.
	 * @param string $uid Caller.
	 * @param bool $revoke Revocation.
	 * @return array<string,mixed> Whitelisted observed share.
	 */
	private function shares(array $p, string $uid, bool $revoke): array {
		$a = $p['arguments'];

		$items = $this->reader->shares($a['node_type'], $a['node_id'], $uid);
		$found = [];
		foreach ($items as $share) {
			if ($revoke ? (int)$share['id'] === $a['share_id']
				: ($share['receiver'] ?? '') === $a['recipient']['id'] && ($share['receiverType'] ?? '') === $a['recipient']['type']) $found[] = $share;
		}
		if ($revoke && $found === []) return [];
		if (count($found) !== 1) throw new ToolFailure(SchemaMessages::uncertain());
		return SchemaSnapshot::share($found[0]);
	}
}
