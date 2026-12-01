<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\EventRuleNativeContext;
use OCA\Mcp\Access\Excluding\Events\EventRuleNativePreparation;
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
final class CalendarOccurrenceAdmission implements OccurrenceNativeAdmission, EventRuleNativePreparation {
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
		$context = $this->prepare($actorId, $selection);
		$event = EventExclusionIdentity::administrative($context->scheduled ? 'scheduled' : 'common', $context->uid, $context->scheduled ? null : $context->ownerId);
		return new OccurrenceExclusionIdentity($event, $context->rid);
	}

	/** @return string closed native preparation family */
	public function family(): string { return 'occurrence'; }

	/**
	 * @param string $actorId session actor revalidated by the shared native reader
	 * @param EventRuleSelection $selection exact bounded occurrence selection, never proof of access
	 * @return EventRuleNativeContext fresh native facts, including the owner even for global scheduling scope
	 * @throws InvalidArgumentException when the selection cannot be admitted
	 * @throws PolicyUnavailable when native facts cannot be determined safely
	 */
	public function prepare(string $actorId, EventRuleSelection $selection): EventRuleNativeContext {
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
					return new EventRuleNativeContext($actorId, $snapshot->ownerId, $base->uid, $rid, $scheduled);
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
