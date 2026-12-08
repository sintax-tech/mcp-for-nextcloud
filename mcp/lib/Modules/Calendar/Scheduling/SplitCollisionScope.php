<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use Closure;
use OCA\Mcp\Modules\Calendar\Approval\SeriesSplitContext;
use OCA\Mcp\Modules\Calendar\Composing\InstanceKey;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * Which occurrences of the stored series the collision check of a split leaves out: only those the new series takes
 * over, by original identity at or after the cut. The truncated old series stays visible, including an earlier exception
 * moved onto the new times.
 */
final class SplitCollisionScope {
	/** Static helper only. */
	private function __construct() {}

	/**
	 * @param SeriesSplitContext|null $split The split being planned, or null for any other write.
	 * @return (Closure(VEvent): bool)|null Whether an expanded occurrence of the stored object moves to the new series; null outside a split.
	 */
	public static function excludes(?SeriesSplitContext $split): ?Closure {
		if ($split === null) { return null; }
		$cut = $split->cut->property();
		$key = InstanceKey::of($cut);
		return static function (VEvent $event) use ($cut, $key): bool {
			$identity = $event->{'RECURRENCE-ID'} ?? $event->DTSTART;
			return $identity instanceof DateProperty && $identity->hasTime() === $cut->hasTime() && !InstanceKey::before(InstanceKey::of($identity), $key);
		};
	}
}
