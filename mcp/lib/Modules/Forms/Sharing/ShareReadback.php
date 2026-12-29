<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

use OCA\Mcp\Modules\Forms\Integration\ShareUploads;
use OCA\Mcp\Modules\Forms\Presentation\SharePlan;

/** Compares native Forms and Files state after a sharing write. */
final class ShareReadback {
	/** @param ShareUploads $uploads Native upload folder evidence. */
	public function __construct(private ShareUploads $uploads) {}

	/**
	 * @param array<int,array> $rows Native ACLs keyed by share ID.
	 * @return array<int,array> Exact technical ACLs independently of native display labels.
	 */
	public static function technical(array $rows): array {
		return array_map(static fn (array $row): array => array_intersect_key($row,
			array_flip(['id', 'shareType', 'shareWith', 'permissions'])), $rows);
	}

	/**
	 * @param array<string,mixed> $state Native snapshot used at the final admission.
	 * @param array<string,mixed> $observed Native snapshot after the call.
	 * @param array<int,array> $rows Observed ACLs keyed by share ID.
	 * @param array<string,mixed> $change Admitted technical change.
	 * @param int|null $newId Native ID assigned to the new ACL, if applicable.
	 * @return array|null Observed effect only when the intended state, other ACLs, and applicable Files shares match.
	 */
	public function verify(array $state, array $observed, array $rows, array $change, ?int $newId): ?array {
		$expected = $state['rows'];
		if (isset($change['access'])) {
			return $observed['access'] === $change['access'] && self::technical($rows) === self::technical($expected)
				? $observed['access'] : null;
		}
		$after = $change['after'];
		$id = $newId ?? $change['before']['id'];
		if ($after === null) {
			unset($expected[$id]);
		} else {
			$expected[$id] = ['id' => $id] + $after;
		}
		ksort($expected, SORT_NUMERIC);
		if (self::technical($expected) !== self::technical($rows) || $observed['access'] !== $state['access']) {
			return null;
		}
		if ($change['upload'] !== null) {
			$hasResults = in_array('results', $after['permissions'] ?? [], true);
			$files = $this->uploads->inspect($observed, $after ?? $change['before'], $hasResults, readback: true);
			$matches = array_filter($files['matches']);
			$plannedTarget = $change['upload']['target'];
			if (!$hasResults && $matches !== []) {
				return null;
			}
			if ($hasResults && ($files['target'] === null || !isset($matches[$files['target']])
				|| ($plannedTarget !== null && $plannedTarget !== $files['target']))) {
				return null;
			}
		}
		$result = $after === null ? ['removedShareId' => $id] : SharePlan::row($rows[$id]);
		if (isset($change['fileLink'])) {
			$previousFile = $change['fileLink']['before'];
			$currentFile = $observed['form']->getFileId();
			if ($previousFile !== $currentFile && $currentFile !== null) {
				return null;
			}
			$result['resultsSpreadsheetUnlinked'] = $previousFile !== null && $currentFile === null;
		}
		return $result;
	}
}
