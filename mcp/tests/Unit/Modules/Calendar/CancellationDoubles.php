<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, EventBuilder};
use OCA\Mcp\Modules\Calendar\Deletion\{CancellationReceipt, CancellationSelector, CancelOccurrenceDraft, OccurrenceCancellation, OccurrenceCancellationPolicy};
use OCA\Mcp\Modules\Calendar\Editing\OccurrencePolicy;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, EventRepository, OccurrenceLocator, ScopedCalendarAccess};
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Writing\{CalendarDav, RecurrenceCapacity};
use OCP\AppFramework\Utility\ITimeFactory;

/** Wires the real cancellation work classes over the existing Calendar fixture ports. */
final class CancellationDoubles {
	/** Static construction only. */
	private function __construct() {}

	/** @param ScopedCalendarAccess $access Native-like ACL/scope. @param SharedGuard $shared Shared acknowledgment. @param CalendarDav $dav Effect double. @param CalendarStore $store Read double. @param EventRepository $events Real classification and ETag checks. @param EventBuilder $builder Real change stamps. @param AttendeeResolver $attendees Test-owned account directory. @param Scheduling $scheduling Real invitation projection. @param ITimeFactory $time Test clock. @param GrantPolicy $grants Explicit test permissions. @param RecurrenceCapacity $capacity Independent no-effect native-admission double. @return CancelOccurrenceDraft Real per-operation preparation. */
	public static function draft(ScopedCalendarAccess $access, SharedGuard $shared, CalendarDav $dav, CalendarStore $store,
		EventRepository $events, EventBuilder $builder, AttendeeResolver $attendees, Scheduling $scheduling,
		ITimeFactory $time, GrantPolicy $grants, RecurrenceCapacity $capacity): CancelOccurrenceDraft {
		return new CancelOccurrenceDraft($access, $shared, $events, new CancellationSelector(new OccurrenceLocator()),
			new OccurrenceCancellationPolicy($grants, new OccurrencePolicy($grants, $attendees)), new OccurrenceCancellation($builder),
			new CancellationReceipt($dav, $store, $events, $scheduling), $time, $capacity);
	}
}
