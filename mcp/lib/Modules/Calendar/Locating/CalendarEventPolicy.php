<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Platform\Dav\Calendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;
use Sabre\VObject\Property\ICalendar\Period;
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
			if (!self::hasFloatingEvent($event)) continue;
			$floating = true;
			$required = $required || $policy->applicableOccurrenceIds($actorId, $calendar->ownerId, (string)$event->UID) !== [];
		}
		return $floating ? $calendar->resolveTimezone($required) : new DateTimeZone('UTC');
	}

	/** @param VCalendar $object Current native original object. @return bool Whether native collection timezone could affect any event identity. */
	public static function hasFloating(VCalendar $object): bool {
		foreach ($object->select('VEVENT') as $event) { if (self::hasFloatingEvent($event)) return true; }
		return false;
	}

	/** @param VEvent $event Native component. @return bool Any floating start or original recurrence date, including repeated RDATE properties. */
	private static function hasFloatingEvent(VEvent $event): bool {
		foreach (['DTSTART', 'RECURRENCE-ID', 'RDATE', 'EXDATE'] as $name) {
			foreach ($event->select($name) as $date) {
				if ($date instanceof DateProperty && $date->hasTime() && $date->isFloating()) return true;
			}
		}
		return false;
	}

	/** @param VEvent $source FULL-visible master, never mutated. @param EventRuleSnapshot $policy Current complete operation policy.
	 * @param string $actorId Operation actor. @param string $ownerId Native owner. @param DateTimeZone $timezone Resolved floating zone.
	 * @return VEvent Projection-only master with protected RIDs represented identically to ordinary native exclusions.
	 */
	public static function projectSource(VEvent $source, EventRuleSnapshot $policy, string $actorId, string $ownerId, DateTimeZone $timezone): VEvent {
		try {
			$ids = $policy->applicableOccurrenceIds($actorId, $ownerId, (string)$source->UID);
			if ($ids === []) return $source;
			$copy = clone $source; $keys = array_fill_keys(array_map(static fn ($id): string => $id->key(), $ids), true);
			foreach ($copy->select('RDATE') as $property) {
				// RecurrencePlan never publishes PERIODs in dates; keep native start/end bytes and project only EXDATE.
				if ($property instanceof Period) continue;
				if (!$property instanceof DateProperty) throw new PolicyUnavailable('Calendar item policy unavailable');
				$raw = explode(',', $property->getValue()); $keep = [];
				foreach ($property->getDateTimes($timezone) as $index => $date) {
					$id = $property->hasTime() ? OccurrenceRecurrenceId::instant(DateTimeImmutable::createFromInterface($date)) : OccurrenceRecurrenceId::date($date->format('Ymd'));
					if (!isset($keys[$id->key()])) $keep[] = $raw[$index];
				}
				if ($keep === []) $copy->remove($property); else $property->setValue(implode(',', $keep));
			}
			$existing = [];
			foreach ($copy->select('EXDATE') as $property) {
				if (!$property instanceof DateProperty) throw new PolicyUnavailable('Calendar item policy unavailable');
				foreach ($property->getDateTimes($timezone) as $date) {
					$id = $property->hasTime() ? OccurrenceRecurrenceId::instant(DateTimeImmutable::createFromInterface($date)) : OccurrenceRecurrenceId::date($date->format('Ymd'));
					$existing[$id->key()] = true;
				}
			}
			foreach ($ids as $id) {
				if (isset($existing[$id->key()])) continue;
				$property = clone $source->DTSTART; $property->name = 'EXDATE';
				if (!$property instanceof DateProperty || ($id->type() === 'date') === $property->hasTime()) continue;
				$date = new DateTimeImmutable($id->value(), new DateTimeZone('UTC'));
				$format = !$property->hasTime() ? 'Ymd' : (str_ends_with($property->getValue(), 'Z') ? 'Ymd\THis\Z' : 'Ymd\THis');
				$property->setValue($date->setTimezone($property->getDateTime($timezone)->getTimezone())->format($format));
				$copy->add($property);
			}
			return $copy;
		} catch (Throwable) { throw new PolicyUnavailable('Calendar item policy unavailable'); }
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
