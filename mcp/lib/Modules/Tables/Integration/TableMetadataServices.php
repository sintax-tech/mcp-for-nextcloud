<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** Fixed metadata readers for native origin resolution and resource enumeration, without row/cell services. */
interface TableMetadataServices {
	/** @param string $kind table/view/column/row/shares. @param string $uid Explicit user. @return object Native metadata reader. */
	public function get(string $kind, string $uid): object;
}
