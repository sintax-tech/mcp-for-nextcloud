<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Native selected-item identity is indeterminate; only picker item adapters may omit it without admitting it. */
final class FloatingTimezoneUnavailable extends PolicyUnavailable {
	/** Uniform refusal without UID, timezone literal, native response or exception chain. */
	public function __construct() { parent::__construct('Native event selection unavailable'); }
}
