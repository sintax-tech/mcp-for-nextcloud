<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages, SchemaSnapshot};
use OCA\Mcp\Modules\Tables\Reading\{RelationLabel, ViewFilterAudience};
use OCA\Mcp\Modules\Tables\TablesUnavailableException;
use OCA\Mcp\Modules\Tables\Writing\{ColumnReferenceChanges, RelationWriteGate};
use OCA\Mcp\Platform\Text\VisibleText;

/**
 * What a column refers to by name or by id, checked again in every preparation: its technical name, unique in the table, and
 * the target of a relation, which the user must read. A missing target, one without access and one outside the scope of the
 * account end in the same refusal, without a name. The IDs of a relation whose target the user no longer reads are not shown.
 */
final class ColumnReferences {
	/**
	 * @param SchemaServices $services native metadata
	 * @param RelationWriteGate $gate the check a relation value passes, within the scope of the account
	 * @param NodeAudience $audience whether other people may open the table
	 * @param TablesWriteCapabilities $capabilities whether Tables checks the target itself
	 */
	public function __construct(private SchemaServices $services, private RelationWriteGate $gate, private NodeAudience $audience,
		private TablesWriteCapabilities $capabilities) {
	}

	/**
	 * @param array<string, mixed> $p authorized base of a column plan
	 * @param bool $create whether the column is new
	 * @param string $uid authenticated user UID
	 * @return array<string, mixed> the plan with native changes and, for a new target or label, what it discloses
	 * @throws ToolFailure when the name is taken, or the relation cannot be used
	 */
	public function resolve(array $p, bool $create, string $uid): array {
		$current = $create ? null : $p['preserved'];
		$p['changes'] = ColumnReferenceChanges::of($p['changes'], $current);
		if (isset($p['changes']['technicalName'])) $p = $this->name($p, $current, $uid);
		if (($current['type'] ?? $p['changes']['type'] ?? '') !== 'relation') return $p;
		if (!$this->capabilities->supports(TablesWriteCapabilities::RELATION)) throw new ToolFailure(RelationMessages::unsupported());
		$changed = isset($p['changes']['customSettings']);
		if ($current !== null && !self::reads($this->gate, $current, $uid, $p['version'])) {
			$p['before'] = SchemaSnapshot::withoutRelation($p['before']);
			// A new label is checked below and shown; without one the plan and the receipt only say that a relation exists.
			$p['relationHidden'] = !$changed;
			if (!$changed) $p['notes'][] = RelationMessages::hidden();
		}
		return $changed ? $this->relation($p, $uid) : $p;
	}

	/**
	 * @param RelationWriteGate $gate the check of a target, within the scope of the account
	 * @param array<string, mixed> $column native relation column
	 * @param string $uid authenticated user UID
	 * @param string $version installed Tables version
	 * @return bool whether the user reads the target and the label the column has
	 * @throws TablesUnavailableException when Tables is not available for the user
	 */
	public static function reads(RelationWriteGate $gate, array $column, string $uid, string $version): bool {
		try {
			$gate->check($column, $uid, $version);
			return true;
		} catch (TablesUnavailableException $e) {
			throw $e;
		} catch (ToolFailure) {
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $p plan with a technical name
	 * @param array<string, mixed>|null $current native snapshot, null for a new column
	 * @param string $uid authenticated user UID
	 * @return array<string, mixed> the plan with the current name next to the new one
	 * @throws ToolFailure when the version has no technical names, or another column has it
	 */
	private function name(array $p, ?array $current, string $uid): array {
		if ($p['profile'] === '1.0.10') throw new ToolFailure(SchemaMessages::incompatible());
		$name = $p['changes']['technicalName'];
		$columns = SchemaNativeCalls::run(fn (): array => $this->services->get('columnMapper', $uid)->findAllByTable($p['arguments']['table_id']));
		foreach ($columns as $column) {
			$data = (array)$column->jsonSerialize();
			if (($data['technicalName'] ?? null) === $name && (int)$data['id'] !== (int)($current['id'] ?? 0)) throw new ToolFailure(RelationMessages::nameTaken());
		}
		if ($current !== null) {
			$p['before']['technicalName'] = $current['technicalName'] ?? null;
			if ($p['before']['technicalName'] !== $name) $p['notes'][] = RelationMessages::nameChange();
		}
		return $p;
	}

	/**
	 * @param array<string, mixed> $p plan with a relation to write
	 * @param string $uid authenticated user UID
	 * @return array<string, mixed> the plan with the names behind the ids, and the separate confirmation when others may see them
	 * @throws ToolFailure the one refusal of a relation, or the one of a view whose rows depend on who opens it
	 */
	private function relation(array $p, string $uid): array {
		$tableId = $p['arguments']['table_id'];
		$settings = $p['changes']['customSettings'];
		try {
			$target = $this->gate->check(['tableId' => $tableId, 'type' => 'relation', 'customSettings' => $settings], $uid, $p['version']);
			if (!RelationLabel::allows($target['label'])) throw new ToolFailure(RelationMessages::refused());
			$node = SchemaNativeCalls::run(fn (): object => $this->services->get($target['type'] . 'Mapper', $uid)->find($target['target']));
		} catch (TablesUnavailableException $e) {
			throw $e;
		} catch (ToolFailure) {
			throw new ToolFailure(RelationMessages::refused());
		}
		if (ViewFilterAudience::dependsOnReader($target['filter'])) throw new ToolFailure(RelationMessages::personalFilter());
		$p['relationState'] = $target;
		$p['relation'] = [
			'target' => ['type' => $target['type'], 'id' => $target['target']] + VisibleText::fields(['title' => (string)$node->getTitle()], ['title']),
			'label' => ['id' => (int)$target['label']['id']] + VisibleText::fields(['title' => (string)$target['label']['title']], ['title']),
		];
		if ($p['shared'] || $this->audience->of($tableId, null, $uid)['shared']) {
			$p['notes'][] = RelationMessages::disclosure();
			$p['sharedMessage'] = ($p['shared'] ? SchemaMessages::shared() . ' ' : '') . RelationMessages::disclosure() . ' ' . RelationMessages::confirmDisclosure();
			$p['shared'] = true;
		}
		return $p;
	}
}
