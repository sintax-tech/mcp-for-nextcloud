<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, OccurrenceId, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, CancelOccurrenceMessages};
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Recur\{EventIterator, MaxInstancesExceededException, NoInstancesException};

/** Cancels one component without deleting the object or emptying a finite native recurrence set. */
final class OccurrenceCancellation {
	/** @param EventBuilder $builder Existing organizer-owned sequence and change-stamp writer. */
	public function __construct(private EventBuilder $builder) {}

	/** @param StoredEvent $stored Mutable admitted proposal. @param LocatedOccurrence $selected Its original identity and effective component. @param DateTimeImmutable $now Change-stamp clock. @return string exdate, cancelled-override or already-cancelled. @throws CalendarException Before mutation when this is the last live finite occurrence or native expansion cannot prove otherwise. */
	public function apply(StoredEvent $stored, LocatedOccurrence $selected, DateTimeImmutable $now): string {
		$master = $stored->master();
		if ($master === null) { throw CalendarException::notFound(); }
		if (strtoupper((string)$selected->event->STATUS) === 'CANCELLED'
			|| (!$selected->existing && CancellationSelector::excluded($master, $selected->id))) { return 'already-cancelled'; }
		$this->requireAnotherOccurrence($stored, $selected->id);
		if (isset($selected->event->ATTENDEE)) {
			$selected->id->applyTo($selected->event);
			$selected->event->STATUS = 'CANCELLED';
			$this->builder->touch($selected->event, $now);
			if (!$selected->existing) {
				$stored->vcalendar->add($selected->event);
				// The native broker follows the new instance CANCEL with a master REQUEST. Its EXDATE must
				// retain the cancellation when that REQUEST replaces the recipient's components.
				$this->exclude($master, $selected->id, $now);
			}
			return 'cancelled-override';
		}
		if ($selected->existing) { $stored->vcalendar->remove($selected->event); }
		$this->exclude($master, $selected->id, $now);
		return 'exdate';
	}

	/** @param VEvent $master Admitted series master. @param OccurrenceId $id Original typed identity to exclude. @param DateTimeImmutable $now Clock for the master's changed exclusion set. @return void Preserve existing exclusion properties and append only the selected identity when absent. */
	private function exclude(VEvent $master, OccurrenceId $id, DateTimeImmutable $now): void {
		if (!CancellationSelector::excluded($master, $id)) {
			$rid = $id->property(); $parameters = [];
			foreach (['VALUE', 'TZID'] as $name) { if (isset($rid[$name])) { $parameters[$name] = (string)$rid[$name]; } }
			$master->add('EXDATE', $rid->getValue(), $parameters);
		}
		$this->builder->touch($master, $now);
	}

	/** @param StoredEvent $stored Native original set, including exclusions and moved/cancelled exceptions. @param OccurrenceId $id Instance to remove. @return void Infinite sets or any other live native instance prove the object will not become empty. @throws CalendarException When no other live instance exists or native bounds are reached. */
	private function requireAnotherOccurrence(StoredEvent $stored, OccurrenceId $id): void {
		try {
			$iterator = new EventIterator($stored->vcalendar, (string)$stored->master()?->UID);
			if ($iterator->isInfinite()) { return; }
			while ($iterator->valid()) {
				$event = $iterator->getEventObject();
				$identity = $event->{'RECURRENCE-ID'} ?? $event->DTSTART;
				if (strtoupper((string)$event->STATUS) !== 'CANCELLED' && !$id->matches($identity)) { return; }
				$iterator->next();
			}
		} catch (MaxInstancesExceededException) { throw CalendarException::limit(CalendarMessages::expansionLimit()); }
		catch (NoInstancesException) { /* Empty imported sets cannot justify another cancellation. */ }
		throw CalendarException::blocked(CancelOccurrenceMessages::lastOccurrence());
	}
}
