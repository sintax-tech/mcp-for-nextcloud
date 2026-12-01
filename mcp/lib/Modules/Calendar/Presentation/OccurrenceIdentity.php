<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use DateTimeZone;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime;

/** Identity facts from an expanded instance and its FULL-visible original master, without a second expansion. */
final class OccurrenceIdentity {
	/** Static projection only. */
	private function __construct() {}

	/**
	 * @param VEvent $event Expanded instance, already classified FULL by the caller.
	 * @param VEvent|null $source FULL-visible stored master of this UID, before Sabre removed its recurrence fields.
	 * @return array<string, mixed> Original identity, pattern and exception state; absent for singles or hidden sources.
	 */
	public static function fields(VEvent $event, ?VEvent $source): array {
		if ($source === null) { return []; }
		$calendar = $source->parent;
		$overrides = [];
		foreach ($calendar instanceof VCalendar ? $calendar->select('VEVENT') : [] as $candidate) {
			if ((string)$candidate->UID === (string)$source->UID && isset($candidate->{'RECURRENCE-ID'})) { $overrides[] = $candidate; }
		}
		if (!isset($source->RRULE) && !isset($source->RDATE) && $overrides === []) { return []; }
		$id = $event->{'RECURRENCE-ID'} ?? $event->DTSTART;
		if (!$id instanceof DateTime) { return []; }
		$date = $id->getDateTime(new DateTimeZone('UTC'));
		$value = $id->hasTime() ? $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : $date->format('Y-m-d');
		$exception = false;
		foreach ($overrides as $candidate) {
			$rid = $candidate->{'RECURRENCE-ID'};
			if (!$rid instanceof DateTime || $rid->hasTime() !== $id->hasTime()) { continue; }
			$other = $rid->getDateTime(new DateTimeZone('UTC'));
			if ($id->hasTime() ? $other->getTimestamp() === $date->getTimestamp() : $other->format('Y-m-d') === $value) {
				$exception = true;
				break;
			}
		}
		return ['recurrenceId' => $value, 'recurrence' => RecurrencePlan::stored($source),
			'exception' => $exception, 'cancelled' => strtoupper((string)($event->STATUS ?? '')) === 'CANCELLED'];
	}
}
