<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use OCA\Mcp\Modules\Calendar\Writing\SchedulingStatusProjection;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime;

/** Compares the persisted cancellation and the original remainder without confusing native scheduling status with event edits. */
final class CancellationReadback {
	/** Static read projections only. */
	private function __construct() {}

	/** @param VCalendar $calendar Admitted readback. @param string $uid Original UID. @param OccurrenceId $id Selected original identity. @return bool A cancelled override wins over a master's exclusion, exactly as a live override wins over EXDATE. */
	public static function cancelled(VCalendar $calendar, string $uid, OccurrenceId $id): bool {
		$excluded = false; $overrides = [];
		foreach ($calendar->select('VEVENT') as $event) {
			if ((string)$event->UID !== $uid) { continue; }
			$rid = $event->{'RECURRENCE-ID'};
			if ($rid === null) { $excluded = CancellationSelector::excluded($event, $id); }
			elseif ($rid instanceof DateTime && $id->matches($rid)) { $overrides[] = $event; }
		}
		return $overrides === [] ? $excluded : count($overrides) === 1 && strtoupper((string)$overrides[0]->STATUS) === 'CANCELLED';
	}

	/** @param VCalendar $proposed Proposed entire object. @param VCalendar $observed Independently read native result. @param bool $notify Native scheduling may change SCHEDULE-STATUS parameters only. @return bool Persisted proposal matches after the permitted native status projection. */
	public static function matches(VCalendar $proposed, VCalendar $observed, bool $notify): bool {
		return self::canonical(clone $proposed, $notify) === self::canonical(clone $observed, $notify);
	}

	/** @param VCalendar $before Unmodified object before the PUT. @param VCalendar $observed Persisted object. @param string $uid Original UID. @param OccurrenceId $id Selected original identity. @param string $mode Proposed representation. @param bool $notify Whether scheduling-status changes were requested. @param bool $existingOverride Whether the selected override existed before cancellation; only a new invited override also changes the master exclusion. @return bool Original components and properties outside the explicitly cancelled scope are unchanged. */
	public static function preserved(VCalendar $before, VCalendar $observed, string $uid, OccurrenceId $id, string $mode, bool $notify, bool $existingOverride = true): bool {
		$masterExclusion = $mode === 'exdate' || ($mode === 'cancelled-override' && !$existingOverride);
		$projection = static function (VCalendar $input) use ($uid, $id, $masterExclusion, $notify): string {
			$copy = clone $input;
			foreach ($copy->select('VEVENT') as $event) {
				if ((string)$event->UID !== $uid) { continue; }
				$rid = $event->{'RECURRENCE-ID'};
				if ($rid instanceof DateTime && $id->matches($rid)) { $copy->remove($event); continue; }
				if ($rid === null && $masterExclusion) {
					CancellationSelector::removeExclusion($event, $id);
					foreach (['SEQUENCE', 'DTSTAMP', 'LAST-MODIFIED'] as $name) { unset($event->{$name}); }
				}
			}
			return self::canonical($copy, $notify);
		};
		return $projection($before) === $projection($observed);
	}

	/** @param VCalendar $copy Detached projection. @param bool $notify Scheduling was requested on the actual PUT. @return string Canonical parsed content without native-only delivery annotations when requested. */
	private static function canonical(VCalendar $copy, bool $notify): string {
		if ($notify) { SchedulingStatusProjection::strip($copy); }
		return $copy->serialize();
	}
}
