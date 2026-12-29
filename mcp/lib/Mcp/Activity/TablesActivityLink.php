<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

/** Native Tables read and link, implemented within the module. */
interface TablesActivityLink {
	/** @param string $actor Authenticated reader. @param string $kind Table, view or application.
	 * @param int $id Native identity. @return string|null Current native route. */
	public function url(string $actor, string $kind, int $id): ?string;
}
