<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

/** One import as it was planned: what the person sees and what the confirmed call hands to Tables. */
final readonly class ImportDecision {
	/**
	 * @param int $tableId table that gets the rows
	 * @param array<string, mixed> $source metadata of the file, ETag included
	 * @param array<int, array<string, mixed>> $config where each column of the file goes
	 * @param ImportRows $rows what Tables is expected to make of each line
	 * @param bool $owned whether the table is the user's own
	 * @param array<string, mixed> $plan the signed plan
	 */
	public function __construct(public int $tableId, public array $source, public array $config, public ImportRows $rows, public bool $owned, public array $plan) {
	}
}
