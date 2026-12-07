<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use DateTimeZone;
use OCA\Mcp\Db\IdentityKey;
use Sabre\VObject\Component\VCalendar;

/** Internal native read result; never serialize this object into administrative responses, receipts or logs. */
final readonly class PersonalEventSnapshot {
	/**
	 * @param string $ownerId Exact native owner of the calendar, not necessarily the session actor of a share.
	 * @param VCalendar $calendar Fresh original object with unexpanded RID/DTSTART/VTIMEZONE, already read with native ACL/CLASS.
	 * @param DateTimeZone $timezone Native calendar timezone for floating dates; not the client's claimed zone.
	 */
	public function __construct(public string $ownerId, public VCalendar $calendar, public DateTimeZone $timezone) {
		IdentityKey::user($ownerId);
	}
}
