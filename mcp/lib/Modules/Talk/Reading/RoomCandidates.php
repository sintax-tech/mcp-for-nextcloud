<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Reading;

/** Raw rooms before names, counts, history or page construction. */
interface RoomCandidates {
	/** @param string $actor authenticated caller @return iterable<object> unenhanced room candidates */
	public function forUser(string $actor): iterable;
}
