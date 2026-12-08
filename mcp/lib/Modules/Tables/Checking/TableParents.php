<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

/** Minimal native metadata needed to apply a table selection to child objects. */
interface TableParents {
	/** @param string $uid Actor. @param string $kind table/view/column/row. @param int $id Child ID. @return int|null Actual table (the ID itself for an existing table), or null for a missing/invalid child. */
	public function tableOf(string $uid, string $kind, int $id): ?int;
}
