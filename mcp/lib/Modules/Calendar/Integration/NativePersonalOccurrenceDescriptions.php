<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{OccurrenceRecurrenceId, PersonalEventPointer, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use OCP\IUserSession;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime;
use Throwable;

/** Native labels of at most fifty own marks by exact pointer and original RID, without a UID scan or invented title. */
final class NativePersonalOccurrenceDescriptions {
	/** @param PersonalEventSource $source Exact native GET/ACL/CLASS reader.
	 * @param IUserSession $session Enabled owner checked even for empty or legacy-pointer batches.
	 * @param EventExpander $expander Shared native page loop with its iteration ceiling.
	 * @param OccurrenceRecurrenceIdReader $ids Canonical original RID reader.
	 */
	public function __construct(private PersonalEventSource $source, private IUserSession $session,
		private EventExpander $expander, private OccurrenceRecurrenceIdReader $ids) {}

	/** @param string $actorId Enabled own session. @param array $marks Exact uid/rid/pointer records by own mark id, at most fifty.
	 * @return array Exact input keys, unavailable without labels; no policy or native facts are exposed.
	 * @throws InvalidArgumentException Invalid/foreign batch before any content read.
	 * @throws PolicyUnavailable Indeterminate native lookup, never a partial set of labels.
	 */
	public function describe(string $actorId, array $marks): array {
		$this->validate($actorId, $marks);
		$result = [];
		foreach ($marks as $id => $mark) {
			$result[$id] = ['available' => false];
			if ($mark['pointer'] === null) continue;
			try {
				$snapshot = $this->source->readPointer($actorId, $mark['pointer'], $mark['uid']);
				$result[$id] = $this->label($snapshot, $mark['uid'], $mark['rid']);
			} catch (InvalidArgumentException|FloatingTimezoneUnavailable) { /* Missing, unreadable or replaced exact object: the mark remains valid. */ }
			catch (Throwable) { throw new PolicyUnavailable('Native occurrence descriptions unavailable'); }
		}
		return $result;
	}

	/** @param PersonalEventSnapshot $snapshot Fresh native data. @param string $uid Exact expected UID.
	 * @param OccurrenceRecurrenceId $rid Original typed occurrence id. @return array Native label or unavailable without one.
	 */
	private function label(PersonalEventSnapshot $snapshot, string $uid, OccurrenceRecurrenceId $rid): array {
		$calendar = clone $snapshot->calendar;
		try {
			$anchor = $this->anchor($calendar, $snapshot->timezone, $uid, $rid);
			$page = $this->expander->page($calendar, $anchor->modify('-1 second'), $anchor->modify('+1 day'), 0, 1, $snapshot->timezone,
				fn (VEvent $event): bool => (string)($event->UID ?? '') === $uid && $this->ids->fromEvent($event, $snapshot->timezone)->key() === $rid->key());
			if ($page['hasMore']) throw new PolicyUnavailable();
			if ($page['items'] === []) return ['available' => false];
			return ['available' => true, 'title' => (string)($page['items'][0]['event']->SUMMARY ?? '')];
		} finally { $calendar->destroy(); }
	}

	/** Native override DTSTART determines the verification window; the original RID still determines identity.
	 * @param VCalendar $calendar Original native object. @param DateTimeZone $zone Native calendar zone.
	 * @param string $uid Expected UID. @param OccurrenceRecurrenceId $rid Exact original id.
	 * @return DateTimeImmutable Actual override start, or the nominal original instant/civil date.
	 */
	private function anchor(VCalendar $calendar, DateTimeZone $zone, string $uid, OccurrenceRecurrenceId $rid): DateTimeImmutable {
		$events = $calendar->select('VEVENT');
		if ($events === []) throw new PolicyUnavailable();
		$override = null;
		foreach ($events as $event) {
			if ((string)($event->UID ?? '') !== $uid) throw new InvalidArgumentException();
			if (!isset($event->{'RECURRENCE-ID'}) || $this->ids->fromEvent($event, $zone)->key() !== $rid->key()) continue;
			if ($override !== null) throw new PolicyUnavailable();
			$override = $event;
		}
		if ($override !== null) {
			if (!$override->DTSTART instanceof DateTime) throw new PolicyUnavailable();
			return DateTimeImmutable::createFromInterface($override->DTSTART->getDateTime($zone));
		}
		$value = $rid->type() === 'date'
			? DateTimeImmutable::createFromFormat('!Ymd', $rid->value(), $zone)
			: DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $rid->value(), new DateTimeZone('UTC'));
		if ($value === false) throw new PolicyUnavailable();
		return $value;
	}

	/** @param string $actorId Session owner. @param array $marks Complete bounded batch.
	 * @return void @throws InvalidArgumentException Bad session, excessive batch or malformed record before any GET.
	 */
	private function validate(string $actorId, array $marks): void {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$user->isEnabled() || $user->getUID() !== $actorId || count($marks) > 50) throw new InvalidArgumentException();
			foreach ($marks as $id => $mark) {
				if (!is_string($id) || $id === '' || !is_array($mark)) throw new InvalidArgumentException();
				$keys = array_keys($mark);
				sort($keys);
				if ($keys !== ['pointer', 'rid', 'uid'] || !is_string($mark['uid']) || !$mark['rid'] instanceof OccurrenceRecurrenceId
					|| ($mark['pointer'] !== null && !$mark['pointer'] instanceof PersonalEventPointer)) throw new InvalidArgumentException();
				EventExclusionIdentity::personal($actorId, $mark['uid']);
			}
		} catch (Throwable) { throw new InvalidArgumentException('Occurrence descriptions unavailable'); }
	}
}
