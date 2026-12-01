<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\EventRuleSelection;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceNativeAdmission;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSource;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceRecurrenceIdReader;
use Throwable;

/** Fresh shared native read and Sabre expansion before issuing an intentional owner's administrative reference. */
final class CalendarOccurrenceAdmission implements OccurrenceNativeAdmission {
	/**
	 * @param PersonalEventSource $source shared enabled-session/ACL/CLASS/UID re-reader, without MCP filters
	 * @param EventExpander $expander existing bounded native recurrence expansion
	 * @param OccurrenceRecurrenceIdReader $ids original typed native RID, without source mutation
	 */
	public function __construct(private PersonalEventSource $source, private EventExpander $expander, private OccurrenceRecurrenceIdReader $ids) {}

	/**
	 * Must run outside the policy mutex: this class does native I/O but never persists or issues a reference itself.
	 * @param string $actorId session actor revalidated by the shared native source on every call
	 * @param EventRuleSelection $selection occurrence wrapper with exact pointers and bounded original query
	 * @return OccurrenceExclusionIdentity administrative scope derived only from fresh native content and owner
	 * @throws InvalidArgumentException uniformly for missing, unreadable, mismatching or unsupported selections
	 * @throws PolicyUnavailable when native admission cannot be safely determined
	 */
	public function admit(string $actorId, EventRuleSelection $selection): OccurrenceExclusionIdentity {
		if (!$selection instanceof PersonalOccurrenceSelection) throw new InvalidArgumentException('Invalid occurrence selection');
		try {
			$base = $selection->baseSelection();
			$snapshot = $this->source->read($actorId, $base);
			$calendar = clone $snapshot->calendar;
			try {
				$scheduled = false;
				$found = false;
				foreach ($calendar->select('VEVENT') as $event) {
					if ((string)($event->UID ?? '') !== $base->uid) continue;
					$found = true;
					$scheduled = $scheduled || isset($event->ORGANIZER);
				}
				if (!$found) throw new InvalidArgumentException();
				foreach ($this->expander->occurrences($calendar, $base->query->from, $base->query->to, $snapshot->timezone) as $occurrence) {
					if ((string)($occurrence['event']->UID ?? '') !== $base->uid) continue;
					$rid = $this->ids->fromEvent($occurrence['event'], $snapshot->timezone);
					if ($rid->key() !== $selection->rid->key()) continue;
					$event = EventExclusionIdentity::administrative($scheduled ? 'scheduled' : 'common', $base->uid, $scheduled ? null : $snapshot->ownerId);
					return new OccurrenceExclusionIdentity($event, $rid);
				}
				throw new InvalidArgumentException();
			} finally {
				$calendar->destroy();
			}
		} catch (InvalidArgumentException) {
			throw new InvalidArgumentException('Invalid occurrence selection');
		} catch (Throwable) {
			// Parser/ACL exceptions may contain original UID/RID/title. Do not attach the previous exception.
			throw new PolicyUnavailable('Occurrence admission unavailable');
		}
	}
}
