<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

/** Turns the technical name and the relation of a request into the native fields, before any target is looked up. */
final class ColumnReferenceChanges {
	/** Names Tables keeps for the data of the row itself. */
	private const RESERVED = ['id', 'created_by', 'created_at', 'last_edit_by', 'last_edit_at', 'data'];

	/** Prevents construction of this static conversion. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $changes validated request fields
	 * @param array<string, mixed>|null $current native snapshot of the column, null for a new one
	 * @return array<string, mixed> the same changes with technicalName and customSettings in the native form
	 */
	public static function of(array $changes, ?array $current): array {
		if (isset($changes['technical_name'])) {
			$name = $changes['technical_name'];
			if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1 || in_array($name, self::RESERVED, true)) SchemaRequest::invalid('technical_name');
			$changes['technicalName'] = $name;
		}
		$relation = ($current['type'] ?? $changes['type'] ?? '') === 'relation';
		if ($current === null) {
			if ($relation !== isset($changes['relation'])) SchemaRequest::invalid('relation');
			if ($relation) {
				$changes['customSettings'] = ['relationType' => $changes['relation']['target_type'], 'targetId' => $changes['relation']['target_id'],
					'labelColumn' => $changes['relation']['label_column_id']];
			}
		} elseif (isset($changes['relation_label_column_id'])) {
			if (!$relation) SchemaRequest::invalid('relation_label_column_id');
			// Tables writes the author of the relation itself, so it never goes back from a snapshot.
			$settings = array_diff_key((array)($current['customSettings'] ?? []), ['targetSetBy' => true]);
			$changes['customSettings'] = array_replace($settings, ['labelColumn' => $changes['relation_label_column_id']]);
		}
		unset($changes['technical_name'], $changes['relation'], $changes['relation_label_column_id']);
		return $changes;
	}
}
