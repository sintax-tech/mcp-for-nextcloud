<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\MyDay;

use DateTimeImmutable;

/** Read-only port for overdue and due-today open tasks in routines_my_day. */
interface MyDayTasksRead {
	/**
	 * Overdue and due-today open tasks of the actor, or null when the actor cannot reach Tasks now.
	 *
	 * @param string $userId authenticated actor
	 * @param DateTimeImmutable $dayStart inclusive start of today in the actor's timezone
	 * @param DateTimeImmutable $dayEnd exclusive end of today in the actor's timezone
	 * @param int $limit maximum tasks returned
	 * @return array{overdueCount:int, todayCount:int, tasks:list<array<string, mixed>>, scannedCount:int, scanLimited:bool, truncated:bool}|null
	 */
	public function due(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array;
}
