<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Modules\Tables\Integration\TableQueryScope;

/** Applies scope to the target and every referenced rule before the ordinary reader queries rows. */
final class ScopedRowReader extends RowReader {
	/** @param RowReader $inner Existing reader with a scoped ColumnLookup. @param TableQueryScope $queries Metadata guard. */
	public function __construct(private RowReader $inner, private TableQueryScope $queries) {}
	/** @param RowsRequest $request Validated request. @param string $userId Actor. @return array<string,mixed> Existing bounded page. */
	public function page(RowsRequest $request, string $userId): array {
		$this->queries->rows($userId, $request);
		return $this->inner->page($request, $userId);
	}
}
