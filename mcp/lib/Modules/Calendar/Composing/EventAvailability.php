<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use Sabre\VObject\Component\{VCalendar, VEvent};

/** Maps public event availability to the RFC 5545 time-transparency property. */
final class EventAvailability {
	/** @var array<non-empty-string, non-empty-string> Allowed input values and their canonical iCalendar representations. */
	private const TRANSP = ['busy' => 'OPAQUE', 'free' => 'TRANSPARENT'];

	/** @return list<string> Closed set of values accepted by the Calendar write schema. */
	public static function values(): array {
		return array_keys(self::TRANSP);
	}

	/** @param VEvent $event The component being presented. @return 'busy'|'free' Effective availability, busy by default. */
	public static function read(VEvent $event): string {
		return strtoupper(trim((string)$event->TRANSP)) === self::TRANSP['free'] ? 'free' : 'busy';
	}

	/**
	 * @param VEvent $event Master or individually selected occurrence to edit.
	 * @param array<string, mixed> $arguments Validated tool arguments.
	 * @param VCalendar|null $series Supply only for a whole-series edit of this master and its overrides.
	 * @return void Changes TRANSP only when explicitly requested.
	 */
	public static function apply(VEvent $event, array $arguments, ?VCalendar $series = null): void {
		if (!array_key_exists('availability', $arguments)) {
			return;
		}
		$value = self::TRANSP[$arguments['availability']];
		$event->TRANSP = $value;
		foreach (self::changedOverrides($series, $event, $value) as $override) {
			$override->TRANSP = $value;
		}
	}

	/**
	 * @param VCalendar $series Stored components of an admitted series.
	 * @param VEvent $master The master of that series.
	 * @param 'busy'|'free' $availability Validated requested availability.
	 * @return int Number of stored override properties that would change, including properties added to an override.
	 */
	public static function affectedOverrides(VCalendar $series, VEvent $master, string $availability): int {
		return iterator_count(self::changedOverrides($series, $master, self::TRANSP[$availability]));
	}

	/**
	 * @param VCalendar|null $series Entire calendar object when editing a series.
	 * @param VEvent $master The master of the series being edited.
	 * @param string $transp Canonical target property.
	 * @return iterable<VEvent> Overrides of this series needing a change.
	 */
	private static function changedOverrides(?VCalendar $series, VEvent $master, string $transp): iterable {
		foreach ($series?->select('VEVENT') ?? [] as $event) {
			if (isset($event->{'RECURRENCE-ID'}) && (string)$event->UID === (string)$master->UID && (string)$event->TRANSP !== $transp) {
				yield $event;
			}
		}
	}
}
