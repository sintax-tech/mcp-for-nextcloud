<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\{DateInput, EventBuilder, EventTiming};
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use Sabre\VObject\Component\VEvent;

/** Merges explicit timing fields with the current component, using the published single-event date rules. */
final class EventTimingChange {
	/** @param EventBuilder $builder Existing timing reader. @param DateInput $dates Strict public date and timezone parsing. */
	public function __construct(private EventBuilder $builder, private DateInput $dates) {}

	/**
	 * @param VEvent $event Selected stored component.
	 * @param array<string, mixed> $changes Requested start, end, allDay and timeZone fields.
	 * @param DateTimeZone|null $storedZone Native-resolved TZID that PHP's IANA-only reader cannot recognize.
	 * @return EventTiming Validated timing, retaining each omitted bound.
	 * @throws CalendarArgumentException On invalid dates or a type conversion without both bounds.
	 */
	public function merge(VEvent $event, array $changes, ?DateTimeZone $storedZone = null): EventTiming {
		$current = $this->builder->timing($event);
		$allDay = $changes['allDay'] ?? $current['allDay'];
		if ($allDay !== $current['allDay'] && (!isset($changes['start']) || !isset($changes['end']))) {
			throw new CalendarArgumentException(CalendarMessages::allDayNeedsDates());
		}
		$parse = fn (string $value, string $label) => $allDay ? $this->dates->day($value, $label) : $this->dates->parse($value, $label);
		$start = isset($changes['start']) ? $parse($changes['start'], 'start') : $current['start'];
		$end = isset($changes['end']) ? $parse($changes['end'], 'end') : $current['end'];
		$zone = $allDay ? null : (isset($changes['timeZone']) ? $this->dates->timeZone($changes['timeZone']) : ($current['timeZone'] ?? $storedZone));
		return new EventTiming($start, $end, $allDay, $zone);
	}
}
