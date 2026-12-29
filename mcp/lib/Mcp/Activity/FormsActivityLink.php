<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

/** Native Forms read and link, implemented within the module. */
interface FormsActivityLink {
	/** @param string $actor Authenticated reader. @param int $id Form ID.
	 * @return string|null Current authenticated edit route. */
	public function url(string $actor, int $id): ?string;
}
