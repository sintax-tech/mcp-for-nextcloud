<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Approval;

use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use Sabre\VObject\Component\VEvent;

/** Request-local selected snapshots; the full stored object remains available for ETag and preservation checks. */
final class OccurrenceWriteContext {
	/**
	 * @param OccurrenceId $id Original selector, canonicalized without using the moved DTSTART.
	 * @param VEvent $before Effective instance before the proposal, including inherited master fields.
	 * @param VEvent $after Proposed exception, detached from any subsequent readback.
	 * @param array{email:string, before:string, after:string}|null $participation Own-PARTSTAT facts, absent for organizer edits.
	 * @param array{mode:string, existing:bool}|null $cancellation Cancellation representation and whether a native override already existed.
	 */
	public function __construct(public readonly OccurrenceId $id, public readonly VEvent $before, public readonly VEvent $after,
		public readonly ?array $participation = null, public readonly ?array $cancellation = null) {}
}
