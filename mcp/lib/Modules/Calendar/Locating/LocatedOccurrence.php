<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Sabre\VObject\Component\VEvent;

/** One native occurrence: an existing override attached to the stored object, or a fresh unattached native expansion. */
final class LocatedOccurrence {
	/**
	 * @param OccurrenceId $id Original identity, independent of a moved start.
	 * @param VEvent $event Component to edit; existing overrides keep their unknown fields and subcomponents.
	 * @param bool $existing Whether this is already an override in the stored VCALENDAR.
	 */
	public function __construct(public readonly OccurrenceId $id, public readonly VEvent $event, public readonly bool $existing) {}
}
