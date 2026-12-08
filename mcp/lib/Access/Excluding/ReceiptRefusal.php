<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

/** Shared receipt refusal independent of any family dispatcher, identity, ownership or lifetime state. */
final class ReceiptRefusal {
	public const MESSAGE = 'Protection receipt unavailable';

	/** Constants only; there is no receipt lookup or alternate restoration path. */
	private function __construct() {}
}
