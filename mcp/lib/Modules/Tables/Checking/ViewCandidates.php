<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

/** View candidates without row-count enhancement, under the target user's native ACLs. */
interface ViewCandidates {
	/**
	 * @param string $uid Target user.
	 * @param list<array{table:object,manages:bool}> $tables Tables already admitted by the caller.
	 * @return list<array{view:object,via:list<string>}> Metadata candidates from managed tables, shares and contexts.
	 */
	public function views(string $uid, array $tables): array;
}
