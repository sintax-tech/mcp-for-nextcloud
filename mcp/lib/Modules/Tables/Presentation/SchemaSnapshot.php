<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

/** Only authorized public metadata enters plans and receipts, never raw native entities. */
final class SchemaSnapshot {
	/**
	 * @param array<string,mixed> $data Native metadata.
	 * @param string $kind Entity kind.
	 * @param bool $technicalName Whether the request is about the technical name of the column.
	 * @return array<string,mixed> Safe public snapshot.
	 */
	public static function of(array $data, string $kind, bool $technicalName = false): array {
		$name = $technicalName ? ['technicalName' => $data['technicalName'] ?? null] : [];
		if ($kind === 'column' && is_string($data['selectionDefault'] ?? null)) {
			$decoded = json_decode($data['selectionDefault'], true);
			if (json_last_error() === JSON_ERROR_NONE) $data['selectionDefault'] = $decoded;
		}
		$keys = ['id', 'tableId', 'title', 'description', 'emoji'];
		if ($kind === 'table') $keys[] = 'archived';
		if ($kind === 'view') $keys = SchemaViewSnapshot::keys($keys);
		if ($kind === 'column') {
			$keys = [...$keys, 'type', 'subtype', 'mandatory'];
			foreach (ColumnOptions::TYPE_FIELDS[$data['type'] ?? ''] ?? [] as $field) $keys[] = $field;
			// The target of a relation lives in customSettings; only the three keys the plan is about leave it.
			if (($data['type'] ?? '') === 'relation') {
				$data += ColumnOptions::of('relation', $data);
				$keys = [...$keys, ...ColumnOptions::CUSTOM_SETTINGS['relation']];
			}
		}
		return self::clean(array_intersect_key($data, array_flip($keys))) + $name;
	}
	/** @param array<string,mixed> $snapshot Column snapshot. @return array<string,mixed> The same without the target and the label of a relation, for a user who does not read them. */
	public static function withoutRelation(array $snapshot): array {
		return array_diff_key($snapshot, array_flip(ColumnOptions::CUSTOM_SETTINGS['relation']));
	}
	/** @param array<string,mixed> $snapshot Column snapshot. @return array<string,mixed> Only the target and the label of its relation, empty without one. */
	public static function relation(array $snapshot): array {
		return array_intersect_key($snapshot, array_flip(ColumnOptions::CUSTOM_SETTINGS['relation']));
	}
	/**
	 * @param array<string,mixed> $share Authorized user/group share.
	 * @return array<string,mixed> Closed public representation.
	 */
	public static function share(array $share): array {
		$bits = [];
		foreach (['read', 'create', 'update', 'delete', 'manage'] as $key) $bits[$key] = (bool)($share['permission' . ucfirst($key)] ?? false);
		return ['id' => (int)($share['id'] ?? 0), 'nodeId' => (int)($share['nodeId'] ?? 0), 'nodeType' => $share['nodeType'] ?? '',
			'recipient' => ['type' => $share['receiverType'] ?? '', 'id' => TablesText::clean($share['receiver'] ?? '')], 'permissions' => $bits];
	}
	/**
	 * @param mixed $value Bounded metadata.
	 * @return mixed Clean metadata without internal UUIDs.
	 */
	private static function clean(mixed $value, string|int|null $field = null): mixed {
		if (is_string($value)) {
			return in_array($field, ['title', 'label', 'description', 'emoji', 'numberPrefix', 'numberSuffix', 'textDefault', 'selectionDefault'], true)
				? mb_substr(mb_scrub($value), 0, TablesText::MAX_TEXT) : TablesText::clean($value);
		}
		if ($value instanceof \JsonSerializable) $value = $value->jsonSerialize();
		if (!is_array($value)) return $value;
		unset($value['uuid'], $value['technicalName']);
		foreach ($value as $key => &$item) $item = self::clean($item, $key);
		return $value;
	}

	/** @param array<string,mixed> $snapshot Raw snapshot. @return array<string,mixed> Display copy of the snapshot. */
	public static function display(array $snapshot): array {
		$snapshot = VisibleText::fields($snapshot, ['title', 'emoji', 'numberPrefix', 'numberSuffix', 'selectionDefault'], ['description', 'textDefault']);
		if (is_array($snapshot['selectionOptions'] ?? null)) {
			$snapshot['selectionOptions'] = array_map(static fn ($option) => is_array($option)
				? VisibleText::fields($option, ['label']) : (is_string($option) ? VisibleText::markControls($option) : $option), $snapshot['selectionOptions']);
		}
		if (is_array($snapshot['views'] ?? null)) {
			$snapshot['views'] = array_map(self::display(...), $snapshot['views']);
		}
		return $snapshot;
	}
}
