<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;

/**
 * The closed `recurrence` input of calendar_create_event and calendar_update_event. The rules the schema cannot express (a frequency or dates,
 * count or until, positions and days of the month per frequency, repeated values) are enforced by
 * {@see RecurrenceInput}.
 */
final class RecurrenceSchema {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $description English description of the property for this tool
	 * @param bool $clearsExceptions whether exceptDates may be empty, which on update removes every excluded date
	 * @return array<string, mixed> the optional `recurrence` object; deliberately no default
	 */
	public static function property(string $description = RecurrenceMessages::PROPERTY, bool $clearsExceptions = false): array {
		$date = ['type' => 'string', 'minLength' => 10, 'maxLength' => 40];
		return [
			'type' => 'object', 'additionalProperties' => false, 'description' => $description,
			'properties' => [
				'frequency' => ['type' => 'string', 'enum' => RecurrenceInput::FREQUENCIES, 'description' => RecurrenceMessages::FREQUENCY],
				'interval' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecurrenceInput::MAX_INTERVAL, 'description' => RecurrenceMessages::INTERVAL],
				'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecurrenceInput::MAX_COUNT, 'description' => RecurrenceMessages::COUNT],
				'until' => $date + ['description' => RecurrenceMessages::UNTIL],
				'byDay' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 5], 'description' => RecurrenceMessages::BY_DAY],
				'byMonthDay' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 62, 'items' => ['type' => 'integer', 'minimum' => -31, 'maximum' => 31], 'description' => RecurrenceMessages::BY_MONTH_DAY],
				'byMonth' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12], 'description' => RecurrenceMessages::BY_MONTH],
				'dates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => RecurrenceInput::MAX_DATES, 'items' => $date, 'description' => RecurrenceMessages::DATES],
				'exceptDates' => ['type' => 'array', 'minItems' => $clearsExceptions ? 0 : 1, 'maxItems' => RecurrenceInput::MAX_DATES, 'items' => $date, 'description' => RecurrenceMessages::EXCEPT_DATES],
			],
		];
	}
}
