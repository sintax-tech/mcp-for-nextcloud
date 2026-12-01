<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, OccurrenceId, OccurrenceLocator, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime;

/** Selects a live occurrence or proves that a typed EXDATE already excludes a real native occurrence. */
final class CancellationSelector {
	/** @param OccurrenceLocator $locator Existing bounded native original-identity selection. */
	public function __construct(private OccurrenceLocator $locator) {}

	/** @param StoredEvent $stored Admitted complete series. @param string $selector Original start supplied by the caller. @return LocatedOccurrence Live component, or unattached nominal component for an already-excluded occurrence. @throws CalendarException On unknown, ambiguous or unsupported recurrence data. */
	public function find(StoredEvent $stored, string $selector): LocatedOccurrence {
		$master = $stored->master();
		if (!$stored->recurring() || $master === null) { throw CalendarException::notFound(); }
		$id = OccurrenceId::parse($selector, $master, $stored->vcalendar);
		if (!self::excluded($master, $id)) { return $this->locator->find($stored, $selector); }
		$plain = new StoredEvent($stored->id, $stored->uri, $stored->etag, clone $stored->vcalendar, $stored->policy);
		self::removeExclusion($plain->master(), $id);
		$nominal = $this->locator->find($plain, $selector);
		// An override takes precedence over the master's exclusion in Sabre and may still be a live event.
		return $nominal->existing ? $this->locator->find($stored, $selector) : $nominal;
	}

	/** @param VEvent $master Master with externally stored exclusion properties. @param OccurrenceId $id Typed original identity. @return bool The master's exclusions contain exactly this original identity. @throws CalendarException On an unreadable exclusion. */
	public static function excluded(VEvent $master, OccurrenceId $id): bool {
		foreach ($master->select('EXDATE') as $property) {
			foreach ($property->getParts() as $part) { if (self::partMatches($property, $part, $id)) { return true; } }
		}
		return false;
	}

	/** @param VEvent $master Clone used only to prove original membership. @param OccurrenceId $id Identity to make nominally visible. @return void Other exclusion values and their parameters stay intact. */
	public static function removeExclusion(VEvent $master, OccurrenceId $id): void {
		foreach ($master->select('EXDATE') as $property) {
			$parts = array_values(array_filter($property->getParts(), static fn (string $part): bool => !self::partMatches($property, $part, $id)));
			if ($parts === []) { $master->remove($property); } else { $property->setParts($parts); }
		}
	}

	/** @param mixed $property Stored exclusion property. @param string $part One DATE or DATE-TIME value. @param OccurrenceId $id Original typed identity. @return bool Native time/type comparison of one exclusion value. @throws CalendarException If imported exclusion data cannot be read safely. */
	private static function partMatches(mixed $property, string $part, OccurrenceId $id): bool {
		if (!$property instanceof DateTime) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		$single = clone $property; $single->setValue($part);
		try { return $id->matches($single); }
		catch (\Throwable) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
	}
}
