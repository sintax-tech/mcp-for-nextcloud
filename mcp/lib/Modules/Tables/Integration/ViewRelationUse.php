<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * Whether any relation column points to a view. Tables keeps no reverse index, so the columns of every local table are read
 * through its own mappers, whoever owns them: a relation in a table the user cannot open discloses rows just the same. Only
 * the answer leaves this class, never which table or column it was.
 *
 * Cost: one query for the tables and one for the columns of each group of TABLES_PER_QUERY, only when a filter that depends on
 * the reader is asked for, once for the plan and once for its confirmation. It stops at the first relation to the view. Of
 * a column that is no relation only the type is read. Past MAX_TABLES or MAX_COLUMNS the search ends and the answer is
 * UNKNOWN, as it is when anything could not be read.
 *
 * Memory: at most MAX_TABLES + 1 table entities, because the database limits that query, and one group of columns at a time.
 * The mapper cannot limit the columns of a group: every column of its TABLES_PER_QUERY tables is loaded, with all its fields,
 * before MAX_COLUMNS is counted. Counting them first would take one query for each table.
 */
final class ViewRelationUse {
	/** A relation points to the view. */
	public const USED = 'used';

	/** No relation points to it. */
	public const UNUSED = 'unused';

	/** Not everything could be read, or there is too much to read. */
	public const UNKNOWN = 'unknown';

	/** Most tables whose columns are read. */
	public const MAX_TABLES = 5000;

	/** Most columns looked at. */
	public const MAX_COLUMNS = 50000;

	/** First Tables version with relation columns. */
	private const SINCE = '2.2.0';

	/** Tables per query: bounds the columns in memory, below the parameter limit of every supported database. */
	private const TABLES_PER_QUERY = 100;

	/** @param SchemaServices $services native mappers without a request cache */
	public function __construct(private SchemaServices $services) {
	}

	/** @param int $viewId View already authorized for the user. @param string $uid Caller. @return self::USED|self::UNUSED|self::UNKNOWN Whether a relation points to it; a failure is an answer, never an error. */
	public function of(int $viewId, string $uid): string {
		try {
			if (version_compare($this->services->version(), self::SINCE, '<')) return self::UNUSED;
			// One table past the limit tells that there are more. Never pages: the native query has no order, so they could skip a table.
			$ids = array_map(static fn (object $table): int => (int)$table->getId(), array_values($this->services->get('tableMapper', $uid)->search(null, null, self::MAX_TABLES + 1)));
			$complete = count($ids) <= self::MAX_TABLES;
			$seen = 0;
			foreach (array_chunk(array_slice($ids, 0, self::MAX_TABLES), self::TABLES_PER_QUERY) as $chunk) {
				foreach ($this->services->get('columnMapper', $uid)->findAllByTableIds($chunk) as $column) {
					if (++$seen > self::MAX_COLUMNS) return self::UNKNOWN;
					$points = self::pointsTo($column, $viewId);
					if ($points === true) return self::USED;
					$complete = $complete && $points !== null;
				}
			}
			return $complete ? self::UNUSED : self::UNKNOWN;
		} catch (\Throwable) {
			return self::UNKNOWN;
		}
	}

	/** @param object $column Native column. @param int $viewId View. @return bool|null Whether it is a relation to that view, null when the column cannot be read. */
	private static function pointsTo(object $column, int $viewId): ?bool {
		try {
			if ($column->getType() !== 'relation') return false;
			$settings = $column->getCustomSettingsArray();
			return ($settings['relationType'] ?? '') === 'view' && (int)($settings['targetId'] ?? 0) === $viewId;
		} catch (\Throwable) {
			return null;
		}
	}
}
