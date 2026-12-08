<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Locating;

/** Existing one-to-one identity only, never a create-or-reuse operation. */
interface DirectRoomLookup {
	/** @param string $actor authenticated caller @param string $target requested account @return string|null exact existing token, null only on native absence */
	public function token(string $actor, string $target): ?string;
}
