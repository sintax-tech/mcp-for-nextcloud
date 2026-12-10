<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, OccurrenceMessages};
use Sabre\VObject\Component\VEvent;

/** A native participation reply is addressed to the organizer, not to the other ATTENDEE properties. */
final class ParticipationScheduling {
	/** @param Scheduling $scheduling Existing native invitation/email setting, shared with organizer writes. */
	public function __construct(private Scheduling $scheduling) {}

	/**
	 * @param bool $requested Caller explicitly enabled native scheduling.
	 * @param VEvent $selected Readback of the selected exception.
	 * @param VEvent|null $master Readback of the series; native plugins can store organizer status on its base component.
	 * @return array<string, mixed> Observed organizer status only, suppressed historical attribution when not requested.
	 */
	public function report(bool $requested, VEvent $selected, ?VEvent $master): array {
		$organizer = $selected->ORGANIZER ?? $master?->ORGANIZER;
		$status = $requested ? ($organizer['SCHEDULE-STATUS'] ?? null) : null;
		if ($requested && $status === null && $master?->ORGANIZER !== null && strtolower((string)$master->ORGANIZER) === strtolower((string)$organizer)) {
			$status = $master->ORGANIZER['SCHEDULE-STATUS'] ?? null;
		}
		$code = $status === null ? 'ausente' : explode(';', (string)$status, 2)[0];
		$message = $requested ? OccurrenceMessages::replyHandedOver() : OccurrenceMessages::replySuppressed();
		if ($requested && !$this->scheduling->imipEnabled()) { $message .= ' (' . CalendarMessages::imipDisabled() . ')'; }
		return $this->scheduling->mask(['requested' => $requested, 'imipEnabled' => $this->scheduling->imipEnabled(), 'message' => $message,
			'participants' => $organizer === null ? [] : [['email' => (string)$organizer,
				'scheduleStatus' => $status === null ? null : (string)$status, 'meaning' => CalendarMessages::scheduleStatus($code)]]]);
	}
}
