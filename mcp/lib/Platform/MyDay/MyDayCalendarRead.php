<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\MyDay;

use DateTimeImmutable;

/** Read-only port for today's visible calendar events in routines_my_day. */
interface MyDayCalendarRead {
	/**
	 * Visible events overlapping the actor's civil day, or null when the actor cannot reach Calendar now.
	 *
	 * @param string $userId authenticated actor
	 * @param DateTimeImmutable $dayStart inclusive start of today in the actor's timezone
	 * @param DateTimeImmutable $dayEnd exclusive end of today in the actor's timezone
	 * @param int $limit maximum events returned
	 * @return array{count:int, events:list<array<string, mixed>>, scanLimited:bool, truncated:bool}|null
	 */
	public function today(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array;
}
