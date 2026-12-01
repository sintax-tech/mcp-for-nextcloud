<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, InstanceKey};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceId, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, SeriesSplitMessages};

/**
 * Authority to split a series. The split creates a series and changes the repetition of another, so it needs edit,
 * create, recurrence and its own series.split, all cumulative; occurrence.edit is not involved. Only the organizer of an
 * invited series, or the actor of a series nobody is invited to, may split it: owning the calendar never makes a guest
 * the organizer.
 */
final class SeriesSplitPolicy {
	/** Independent operation, denied by default when it is added to the reserved grant catalog. */
	public const OPERATION = 'series.split';
	/** Grants of the split, in the order they are checked. */
	private const GRANTS = ['edit', 'create', 'recurrence', self::OPERATION];

	/** @param GrantPolicy $grants Current fail-closed grant policy. @param AttendeeResolver $attendees Acting account's native address. */
	public function __construct(private GrantPolicy $grants, private AttendeeResolver $attendees) {}

	/**
	 * @param string $userId Authenticated actor.
	 * @return void Every grant is checked again on each preparation, before anything is read.
	 * @throws CalendarException On the first missing grant.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When policy is unreadable, never treated as permission.
	 */
	public function requireGrants(string $userId): void {
		foreach (self::GRANTS as $operation) {
			if (!$this->grants->granted($userId, 'calendar', $operation)) {
				throw CalendarException::blocked(ArgumentGrants::message('splitFrom', 'calendar.' . $operation));
			}
		}
	}

	/**
	 * @param array<string, mixed> $arguments Validated update arguments with splitFrom.
	 * @return string The selector, as given.
	 * @throws CalendarArgumentException When combined with the occurrence selectors or not a string.
	 */
	public function selector(array $arguments): string {
		if (array_key_exists('recurrenceId', $arguments) || array_key_exists('participationStatus', $arguments)) {
			throw new CalendarArgumentException(SeriesSplitMessages::exclusive(), 'splitFrom', SeriesSplitMessages::exclusive());
		}
		if (!is_string($arguments['splitFrom'] ?? null)) {
			throw new CalendarArgumentException(CalendarMessages::invalidIsoDate('splitFrom'), 'splitFrom');
		}
		return $arguments['splitFrom'];
	}

	/**
	 * The native proof the exclusion gate asks for, decided by the original identity alone: the partition is by
	 * RECURRENCE-ID, so an occurrence moves to the new series exactly when its original identity is at or after the cut.
	 *
	 * @param OccurrenceId $cut Original identity of the cut, typed like the series.
	 * @return Closure(string, string): ?bool false for an identity before the cut, true at or after it, null for a malformed value or the other value type.
	 */
	public function wouldMigrate(OccurrenceId $cut): Closure {
		$key = InstanceKey::of($cut->property());
		$timed = $cut->property()->hasTime();
		return static function (string $type, string $value) use ($key, $timed): ?bool {
			$format = $timed ? 'Ymd\THis\Z' : 'Ymd';
			if ($type !== ($timed ? 'instant' : 'date')) { return null; }
			$date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
			if ($date === false || $date->format($format) !== $value) { return null; }
			return !InstanceKey::before(InstanceKey::instant($date, $timed), $key);
		};
	}

	/**
	 * @param StoredEvent $stored Entire admitted object, including participants of every exception.
	 * @param string $userId Authenticated actor.
	 * @return void Anybody admitted when nobody is invited; otherwise only the organizer of every component that names one.
	 * @throws CalendarException When an invited series has no organizer or another organizer.
	 */
	public function requireRole(StoredEvent $stored, string $userId): void {
		$events = $stored->vcalendar->select('VEVENT');
		$invited = false;
		foreach ($events as $event) { $invited = $invited || isset($event->ATTENDEE); }
		if (!$invited) { return; }
		$actor = 'mailto:' . strtolower($this->attendees->organizer($userId)['email']);
		if ($stored->master()?->ORGANIZER === null) { throw CalendarException::blocked(CalendarMessages::notOrganizer()); }
		foreach ($events as $event) {
			if (isset($event->ORGANIZER) && strtolower((string)$event->ORGANIZER) !== $actor) {
				throw CalendarException::blocked(CalendarMessages::notOrganizer());
			}
		}
	}
}
