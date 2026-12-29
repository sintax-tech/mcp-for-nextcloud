<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Whether any relation column points to a view. Tables keeps no reverse index, so the columns of every local table are read
 * through its own mappers, whoever owns them: a relation in a table the user cannot open discloses rows just the same. Only
 * the answer leaves this class, never which table or column it was.
 */
final class ViewRelationUse {
	/** A relation points to the view. */
	public const USED = 'used';

	/** No relation points to it. */
	public const UNUSED = 'unused';

	/** Tables did not let the columns be read. */
	public const UNKNOWN = 'unknown';

	/** First Tables version with relation columns. */
	private const SINCE = '2.2.0';

	/** Tables per query, below the limit of every supported database. */
	private const CHUNK = 500;

	/** @param SchemaServices $services native mappers without a request cache */
	public function __construct(private SchemaServices $services) {
	}

	/** @param int $viewId View already authorized for the user. @param string $uid Caller. @return self::USED|self::UNUSED|self::UNKNOWN Whether a relation points to it. */
	public function of(int $viewId, string $uid): string {
		if (version_compare($this->services->version(), self::SINCE, '<')) return self::UNUSED;
		try {
			$tables = SchemaNativeCalls::run(fn (): array => $this->services->get('tableMapper', $uid)->findAll());
			$ids = array_map(static fn (object $table): int => (int)$table->getId(), array_values($tables));
			foreach (array_chunk($ids, self::CHUNK) as $chunk) {
				foreach (SchemaNativeCalls::run(fn (): array => $this->services->get('columnMapper', $uid)->findAllByTableIds($chunk)) as $column) {
					if (self::pointsTo((array)$column->jsonSerialize(), $viewId)) return self::USED;
				}
			}
			return self::UNUSED;
		} catch (ToolFailure) {
			return self::UNKNOWN;
		}
	}

	/** @param array<string,mixed> $column Native column. @param int $viewId View. @return bool Whether it is a relation to that view. */
	private static function pointsTo(array $column, int $viewId): bool {
		$settings = (array)($column['customSettings'] ?? []);
		return ($column['type'] ?? '') === 'relation' && ($settings['relationType'] ?? '') === 'view' && (int)($settings['targetId'] ?? 0) === $viewId;
	}
}
