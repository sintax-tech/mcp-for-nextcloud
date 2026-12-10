<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Mcp\Tools\Schema\ReminderSchema;
/** Unchanged event reminder discovery contract. */
final class AlarmSchema {
	/** @return array<string,mixed> Bounded event reminder list. */
	public static function property(): array {
		return ReminderSchema::property();
	}
}
