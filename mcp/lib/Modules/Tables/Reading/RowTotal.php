<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{TablesCalls, TablesServices};
use OCA\Mcp\Modules\Tables\Presentation\RowsMessages;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;

/**
 * How many rows a table or view has, as the Tables screen counts them: for a view the rows its saved filter keeps, never
 * the filter or search of the call. Call it after {@see RowReader::page()}, which applies the scope to the target.
 */
class RowTotal {
	/**
	 * @param TablesServices $services native counts
	 * @param TablesSessionGuard $session checks the session is the caller's, whose rights the count of a table uses
	 * @param ColumnLookup $columns columns of the target
	 * @param RowReader $rows confirms an empty target
	 */
	public function __construct(private TablesServices $services, private TablesSessionGuard $session, private ColumnLookup $columns, private RowReader $rows) {
	}

	/**
	 * Tables logs a failed count and answers 0, so 0 only counts once a read of the rows finds none either.
	 *
	 * @param RowsRequest $request target of the call
	 * @param string $userId authenticated user UID
	 * @return array{total:int|null, totalUnknown?:string} the total, or null with the reason; never 0 for a total that is not known
	 */
	public function of(RowsRequest $request, string $userId): array {
		$id = $request->targetId;
		$view = $request->targetType === 'view';
		try {
			$this->session->assertCaller($userId);
			$rows = $this->services->rowService($userId);
			$views = $view ? $this->services->viewMapper($userId) : null;
			$total = TablesCalls::run(static fn (): int => $views === null ? $rows->getRowsCount($id) : $rows->getViewRowsCount($views->find($id), $userId));
			if ($total > 0) {
				return ['total' => $total];
			}
			$columns = $view ? $this->columns->forView($userId, $id) : $this->columns->forTable($userId, $id);
			$first = $this->rows->page(RowsRequest::of([$request->targetType . '_id' => $id, 'limit' => 1]), $userId);
			// Without a visible column no row can be read, so an empty page proves nothing.
			return $columns !== [] && $first['rows'] === [] ? ['total' => 0] : ['total' => null, 'totalUnknown' => RowsMessages::totalUnconfirmed()];
		} catch (ToolFailure $e) {
			$denied = $e->getPrevious() !== null && TablesCalls::isNotFound($e->getPrevious());
			return ['total' => null, 'totalUnknown' => $denied ? RowsMessages::totalDenied() : RowsMessages::totalUnconfirmed()];
		}
	}
}
