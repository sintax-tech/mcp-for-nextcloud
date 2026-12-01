<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use OCA\Mcp\Platform\Dav\Calendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Throwable;

/** Read-only adapter from complete operation policy to native original UID/RID; it owns no config or expansion loop. */
final class CalendarEventPolicy {
	/** Static pure adapters only. */
	private function __construct() {}

	/** @param VCalendar $calendar Original native object, never mutated. @param EventRuleSnapshot $policy Complete operation snapshot.
	 * @param string $actorId Authenticated actor. @param string $ownerId Actual native calendar owner.
	 * @return VCalendar Read clone without whole excluded series, before any iterator/output limit can count them.
	 * @throws PolicyUnavailable Indeterminate native identity, with no private exception chain.
	 */
	public static function visibleSeries(VCalendar $calendar, EventRuleSnapshot $policy, string $actorId, string $ownerId): VCalendar {
		try {
			$copy = clone $calendar;
			foreach ($copy->select('VEVENT') as $event) {
				if (isset($event->UID) && $policy->excludesSeries($actorId, $ownerId, (string)$event->UID)) { $copy->remove($event); }
			}
			return $copy;
		} catch (Throwable) { throw new PolicyUnavailable('Calendar item policy unavailable'); }
	}

	/** @param Calendar $calendar Resolved native collection with deferred metadata. @param VCalendar $object Current native content.
	 * @param EventRuleSnapshot $policy Complete operation snapshot. @param string $actorId Authenticated actor.
	 * @return DateTimeZone Native floating zone, otherwise the historical UTC without consulting calendar-timezone.
	 */
	public static function timezone(Calendar $calendar, VCalendar $object, EventRuleSnapshot $policy, string $actorId): DateTimeZone {
		$floating = $required = false;
		foreach ($object->select('VEVENT') as $event) {
			foreach (['DTSTART', 'RECURRENCE-ID'] as $name) {
				$date = $event->{$name};
				if (!$date instanceof DateProperty || !$date->hasTime() || !$date->isFloating()) continue;
				$floating = true;
				$required = $required || $policy->applicableOccurrenceIds($actorId, $calendar->ownerId, (string)$event->UID) !== [];
			}
		}
		return $floating ? $calendar->resolveTimezone($required) : new DateTimeZone('UTC');
	}

	/** @param EventRuleSnapshot $policy Complete shared snapshot. @param string $actorId Operation actor.
	 * @param string $ownerId Fresh native owner. @param DateTimeZone $timezone Native floating timezone, never a client claim.
	 * @return Closure(VEvent):bool Generic native-iterator admission, called before accumulation/counting; false never grants ACL.
	 */
	public static function include(EventRuleSnapshot $policy, string $actorId, string $ownerId, DateTimeZone $timezone): Closure {
		return static function (VEvent $event) use ($policy, $actorId, $ownerId, $timezone): bool {
			try {
				if (!isset($event->UID)) { throw new PolicyUnavailable(); }
				$uid = (string)$event->UID;
				if ($policy->excludesSeries($actorId, $ownerId, $uid)) { return false; }
				if ($policy->applicableOccurrenceIds($actorId, $ownerId, $uid) === []) return true;
				$rid = (new OccurrenceRecurrenceIdReader())->fromEvent($event, $timezone);
				return !$policy->excludesOccurrence($actorId, $ownerId, $uid, $rid);
			} catch (Throwable) { throw new PolicyUnavailable('Calendar item policy unavailable'); }
		};
	}
}
