<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventRuleNativeContext, EventRuleNativePreparation, EventRuleSelection, PersonalEventSelection, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Throwable;

/** Native series preparation only; personal identity remains actor+UID even when the original object has ORGANIZER. */
final class CalendarSeriesNativePreparation implements EventRuleNativePreparation {
	/** @param PersonalEventSource $source Shared exact native GET/ACL/CLASS reader, outside the policy mutex. */
	public function __construct(private PersonalEventSource $source) {}

	/** {@inheritDoc} */
	public function family(): string { return 'series'; }

	/** {@inheritDoc} */
	public function prepare(string $actorId, EventRuleSelection $selection): EventRuleNativeContext {
		if (!$selection instanceof PersonalEventSelection) { throw new InvalidArgumentException('Event selection unavailable'); }
		try {
			$snapshot = $this->source->read($actorId, $selection);
			$events = $snapshot->calendar->select('VEVENT');
			if ($events === []) { throw new PolicyUnavailable(); }
			$scheduled = false;
			foreach ($events as $event) {
				if (!isset($event->UID) || (string)$event->UID !== $selection->uid) { throw new InvalidArgumentException(); }
				$scheduled = $scheduled || isset($event->ORGANIZER);
			}
			return new EventRuleNativeContext($actorId, $snapshot->ownerId, $selection->uid, null, $scheduled);
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Event selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native event preparation unavailable'); }
	}
}
