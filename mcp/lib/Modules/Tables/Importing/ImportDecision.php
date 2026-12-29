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
	 * @param string $extension extension of the file
	 * @param array<string, mixed> $source what Files said about the file, its id included
	 * @param string $content bytes the plan was made from, the only ones Tables may get
	 * @param ImportTarget $target the table as the plan found it
	 * @param array<int, array<string, mixed>> $config where each column of the file goes
	 * @param ImportRows $rows what Tables is expected to make of each line
	 * @param array<string, mixed> $plan the signed plan
	 */
	public function __construct(public int $tableId, public string $extension, public array $source, public string $content, public ImportTarget $target, public array $config, public ImportRows $rows, public array $plan) {
	}
}
