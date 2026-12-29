<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{RowCounter, TablesCalls};
use OCA\Mcp\Modules\Tables\Presentation\RowsMessages;

/**
 * How many rows a table or view has, as the Tables screen counts them: for a view the rows its saved filter keeps, never
 * the filter or search of the call. Call it after {@see RowReader::page()}, which applies the scope to the target.
 */
final class RowTotal {
	/**
	 * @param RowCounter $counter native counts
	 * @param ColumnLookup $columns columns of the target the user can see, within their scope
	 * @param RowReader $rows confirms an empty target
	 */
	public function __construct(private RowCounter $counter, private ColumnLookup $columns, private RowReader $rows) {
	}

	/**
	 * Who sees no column of the target sees no row of it either, and is not told how many there are. Tables logs a failed
	 * count and answers 0, so 0 only counts once a read of the rows finds none either.
	 *
	 * @param RowsRequest $request target of the call
	 * @param string $userId authenticated user UID
	 * @return array{total:int|null, totalUnknown?:string} the total, or null with the reason; never 0 for a total that is not known
	 */
	public function of(RowsRequest $request, string $userId): array {
		$id = $request->targetId;
		$unknown = ['total' => null, 'totalUnknown' => RowsMessages::totalUnconfirmed()];
		try {
			$columns = $request->targetType === 'view' ? $this->columns->forView($userId, $id) : $this->columns->forTable($userId, $id);
			$total = $columns === [] ? null : $this->counter->count($request->targetType, $id, $userId);
			if ($total === null || $total > 0) {
				return $total === null ? $unknown : ['total' => $total];
			}
			$first = $this->rows->page(RowsRequest::of([$request->targetType . '_id' => $id, 'limit' => 1]), $userId);
			return $first['rows'] === [] ? ['total' => 0] : $unknown;
		} catch (ToolFailure $e) {
			$denied = $e->getPrevious() !== null && TablesCalls::isNotFound($e->getPrevious());
			return $denied ? ['total' => null, 'totalUnknown' => RowsMessages::totalDenied()] : $unknown;
		}
	}
}
