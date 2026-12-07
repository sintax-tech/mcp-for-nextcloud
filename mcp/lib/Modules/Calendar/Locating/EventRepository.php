<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Access\Excluding\Events\{EventRuleEnforcement, EventRuleSnapshot, OccurrenceRecurrenceId};

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ParseException;
use Sabre\VObject\Reader;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;

/**
 * Finds events by UID for changes, enforcing classification and optimistic concurrency.
 */
class EventRepository {
	/**
	 * @param CalendarStore $store calendar storage port
	 * @param Classification $classification CLASS rules for other owners' calendars
	 * @param EventRuleEnforcement $policy Required current event/occurrence policy, never an optional bypass.
	 */
	public function __construct(
		private CalendarStore $store,
		private Classification $classification,
		private EventRuleEnforcement $policy,
	) {}

	/** @return EventRuleSnapshot Fresh complete policy for one operation; reuse within it, reread on every later preview/confirm/effect.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable If any current rule/reference cannot be read.
	 */
	public function policySnapshot(): EventRuleSnapshot { return $this->policy->snapshot(); }

	/**
	 * Loads an event the user is about to change.
	 *
	 * @param Calendar $calendar calendar already resolved for the user
	 * @param string $uid event UID
	 * @param string $userId acting user
	 * @param string|null $etag expected ETag, when the client sent one
	 * @param OccurrenceRecurrenceId|null $rid Explicit occurrence mutation, validated natively by its caller; null means whole-series effect.
	 * @param EventRuleSnapshot|null $snapshot Optional already loaded operation snapshot; absence always reads current complete policy.
	 * @return StoredEvent the event as stored, checked against classification and the expected ETag
	 * @throws CalendarException when missing, hidden, confidential, unreadable or changed meanwhile
	 */
	public function forChange(Calendar $calendar, string $uid, string $userId, ?string $etag,
		?OccurrenceRecurrenceId $rid = null, ?EventRuleSnapshot $snapshot = null): StoredEvent {
		$snapshot ??= $this->policySnapshot();
		$this->assertAdmitted($calendar, $uid, $userId, $rid, $snapshot);
		return $this->load($calendar, $uid, $userId, $etag, $snapshot);
	}

	/** @param Calendar $calendar Native resolved collection. @param string $uid Exact event UID.
	 * @param string $userId Authenticated actor. @param string|null $etag Expected native version.
	 * @param Closure(StoredEvent):LocatedOccurrence $select Native typed selection only, without mutation, projection or effects.
	 * @return array{StoredEvent,LocatedOccurrence} Both values admitted by one complete snapshot before any caller projection.
	 * @throws CalendarException If series or selected original RID is protected, or native admission fails.
	 */
	public function forOccurrenceChange(Calendar $calendar, string $uid, string $userId, ?string $etag, Closure $select): array {
		$policy = $this->policySnapshot();
		if ($policy->excludesSeries($userId, $calendar->ownerId, $uid)) { throw CalendarException::notFound(); }
		$stored = $this->load($calendar, $uid, $userId, $etag, $policy);
		$selected = $select($stored);
		$original = clone $selected->event;
		$selected->id->applyTo($original);
		(new OccurrenceExclusionGuard(new OccurrenceRecurrenceIdReader()))->assertAllowed(
			$policy, $userId, $calendar->ownerId, $original, CalendarEventPolicy::timezone($calendar, $stored->vcalendar, $policy, $userId));
		return [$stored, $selected];
	}

	/**
	 * Loads a series about to be split. The split admits it through its own gate with this same snapshot first: a
	 * protected occurrence it leaves untouched in the old series must not deny the whole series, as forChange() does.
	 * @param Calendar $calendar Native resolved collection. @param string $uid Exact UID. @param string $userId Actor.
	 * @param string|null $etag Expected native version. @param EventRuleSnapshot $policy Snapshot the split gate admitted.
	 * @return StoredEvent The shared native load, carrying the snapshot. @throws CalendarException Missing, unreadable, confidential or changed.
	 */
	public function forSplit(Calendar $calendar, string $uid, string $userId, ?string $etag, EventRuleSnapshot $policy): StoredEvent {
		return $this->load($calendar, $uid, $userId, $etag, $policy);
	}

	/** @param Calendar $calendar Native collection already admitted by the operation's policy. @param string $uid Exact UID.
	 * @param string $userId Authenticated actor. @param string|null $etag Expected native version.
	 * @param EventRuleSnapshot $policy Complete snapshot already loaded by this operation.
	 * @return StoredEvent Single shared native load with unchanged classification and concurrency checks.
	 * @throws CalendarException Missing, unreadable, confidential or changed content.
	 */
	private function load(Calendar $calendar, string $uid, string $userId, ?string $etag, EventRuleSnapshot $policy): StoredEvent {
		// An object of another component (a task of a calendar that holds both) is as missing as an unknown UID.
		$row = $this->store->objectByUid($calendar->id, $uid, 'VEVENT');
		if ($row === null || $row['deleted']) {
			throw CalendarException::notFound();
		}
		$vcalendar = $this->parse($row['data']);
		if ($vcalendar === null) {
			throw CalendarException::blocked(CalendarMessages::eventUnreadable());
		}
		$this->classification->assertModifiable($vcalendar, $calendar, $userId);
		if ($etag !== null && trim($etag, '"') !== trim($row['etag'], '"')) {
			throw CalendarException::conflict(CalendarMessages::conflictEtag());
		}
		return new StoredEvent($row['id'], $row['uri'], $row['etag'], $vcalendar, $policy);
	}

	/** @param Calendar $calendar Native resolved source or destination, before any content lookup or effect.
	 * @param string $uid Exact UID being transported. @param string $userId Operation actor.
	 * @param OccurrenceRecurrenceId|null $rid Explicit natively validated occurrence, or whole object.
	 * @param EventRuleSnapshot|null $snapshot Shared operation snapshot; absence reads complete current policy.
	 * @return void Both origins must admit a move/transfer. @throws CalendarException Uniform missing response for protected content.
	 */
	public function assertAdmitted(Calendar $calendar, string $uid, string $userId,
		?OccurrenceRecurrenceId $rid = null, ?EventRuleSnapshot $snapshot = null): void {
		$policy = $snapshot ?? $this->policySnapshot();
		$excluded = $rid === null
			? $policy->excludesSeries($userId, $calendar->ownerId, $uid) || $policy->applicableOccurrenceIds($userId, $calendar->ownerId, $uid) !== []
			: $policy->excludesOccurrence($userId, $calendar->ownerId, $uid, $rid);
		if ($excluded) { throw CalendarException::notFound(); }
	}

	/**
	 * @param Calendar $calendar target calendar
	 * @param string $uid event UID
	 * @param string $uri object URI
	 * @throws CalendarException when the UID or the URI is already taken in the calendar
	 */
	public function assertFree(Calendar $calendar, string $uid, string $uri): void {
		if ($this->store->objectByUid($calendar->id, $uid, 'VEVENT') !== null || $this->store->object($calendar->id, $uri) !== null) {
			throw CalendarException::conflict(CalendarMessages::conflictUid());
		}
	}

	/**
	 * @param string $data serialized iCalendar
	 * @return VCalendar|null null when the data is not a valid VCALENDAR
	 */
	public function parse(string $data): ?VCalendar {
		try {
			$parsed = Reader::read($data, Reader::OPTION_FORGIVING);
		} catch (ParseException) {
			return null;
		}
		return $parsed instanceof VCalendar ? $parsed : null;
	}
}
