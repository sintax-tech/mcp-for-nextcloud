<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

use OCA\Mcp\Modules\Tables\Integration\RowBatchReader;
use OCA\Mcp\Modules\Tables\Writing\{RowWritePlan, RowWritePreflight, RowWritePrepared, RowWriteRequest};

/** Everything one row of a list passes, the same for the plan, the confirmed call and the moment before its own write. */
final class CreateRowsCheck {
	/**
	 * @param RowWritePreflight $preflight the checks of tables_create_row, over readers that remember nothing
	 * @param RowWritePlan $plans the state of one row
	 * @param RowBatchReader $reader the values Tables takes now
	 */
	public function __construct(private RowWritePreflight $preflight, private RowWritePlan $plans, private RowBatchReader $reader) {
	}

	/**
	 * The right to read the table comes before every question about its rows, each time.
	 *
	 * @param RowWriteRequest $request the row
	 * @param string $userId authenticated user UID
	 * @return array{request:RowWriteRequest, prepared:RowWritePrepared, state:string} the checked row and what it was checked against
	 */
	public function row(RowWriteRequest $request, string $userId): array {
		$prepared = $this->preflight->prepare($request, $userId);
		$this->reader->assertReadable($prepared->target->tableId, $userId);
		$this->reader->assertAccepted($prepared, $userId);
		return ['request' => $request, 'prepared' => $prepared, 'state' => $this->plans->state(CreateRowsPlan::TOOL, $prepared, $userId)];
	}
}
