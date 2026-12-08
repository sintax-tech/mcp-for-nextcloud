<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Approval;

use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use Sabre\VObject\Component\VCalendar;

/**
 * The second document of a split and what the plan shows about it. Request-local: the UID is generated for this
 * preparation and is not reserved, so a confirmed call prepares again and reports the identity it really wrote.
 */
final class SeriesSplitContext {
	/**
	 * @param OccurrenceId $cut Original identity of the first occurrence of the new series.
	 * @param VCalendar $series New object, with the requested changes applied; clone it before changing it.
	 * @param string $uid UID of the new series.
	 * @param string $uri Object URI the new series would be created at.
	 * @param array{exceptions:int, additionalDates:int, exceptDates:int, requestedDates:int, requestedExceptDates:int} $migrated Identities the new series takes over, and the dates the call adds.
	 * @param list<array{uid:string, method:string, sender:string, recipient:string, instances:list<string>, significantChange:bool}> $newSeriesMessages Native forecast of creating the new series.
	 * @param list<array{uid:string, method:string, sender:string, recipient:string, instances:list<string>, significantChange:bool}> $oldSeriesMessages Native forecast of truncating the old series.
	 * @param list<string> $principals Calendar owner and actor principals used for both forecasts and admissions.
	 * @param bool $notify Whether the call asks for native scheduling.
	 * @param VCalendar $migratedSeries New object as the split migrated it, before the requested changes; clone it before changing it.
	 */
	public function __construct(
		public readonly OccurrenceId $cut,
		public readonly VCalendar $series,
		public readonly string $uid,
		public readonly string $uri,
		public readonly array $migrated,
		public readonly array $newSeriesMessages,
		public readonly array $oldSeriesMessages,
		public readonly array $principals,
		public readonly bool $notify,
		public readonly VCalendar $migratedSeries,
	) {}
}
