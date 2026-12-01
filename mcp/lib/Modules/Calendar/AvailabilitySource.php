<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

use DateTimeInterface;
use OCP\Calendar\IAvailabilityResult;
use OCP\IUser;

/** Native scheduling boundary shared by availability reads and event planning warnings. */
interface AvailabilitySource {
	/**
	 * @param DateTimeInterface $start inclusive UTC instant
	 * @param DateTimeInterface $end exclusive UTC instant
	 * @param IUser $organizer authenticated actor, never a participant impersonation
	 * @param list<string> $attendees requested local email addresses
	 * @return list<IAvailabilityResult> successful native results; omissions stay unknown
	 */
	public function checkAvailability(DateTimeInterface $start, DateTimeInterface $end, IUser $organizer, array $attendees): array;
}
