<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Presentation;
use OCA\Mcp\Mcp\Tools\Schema\ReminderSchema;
/** Closed task reminder contract, extending the shared Calendar bounds. */
final class TaskAlarmSchema {
	/** @return array<string,mixed> Optional replacement list. */
	public static function property(): array {
		$schema = ReminderSchema::property();
		$schema['description'] = 'Optional DISPLAY reminders. Omit to preserve every existing alarm; a supplied list replaces ALL task alarms, including alarms from other clients; [] clears all. Relative reminders require their explicit task date (DUE by default, or DTSTART); date-only anchors use start of day in the calendar client. Notification delivery is not verified.';
		unset($schema['items']['required']);
		$schema['items']['properties']['minutesBefore']['description'] = 'Minutes before the selected task date; 0 means at that date.';
		$schema['items']['properties']['description']['description'] = 'Reminder text; omitted or empty uses the final task title, or Task reminder when untitled.';
		$schema['items']['properties']['related'] = ['type'=>'string','enum'=>['DUE','DTSTART'],'description'=>'Relative anchor; defaults to DUE, with no fallback.'];
		$schema['items']['properties']['at'] = ['type'=>'string','description'=>'Absolute RFC3339 instant with timezone. Mutually exclusive with minutesBefore and related.'];
		return $schema;
	}
}
