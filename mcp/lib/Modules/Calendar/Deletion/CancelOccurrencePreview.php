<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Modules\Calendar\Approval\CalendarDraftApproval;

/** Read-only review of a selected cancellation, separate from its confirmed effect. */
final class CancelOccurrencePreview {
	/** @param CalendarDraftApproval $approval Existing stateless confirmation. @param CancelOccurrenceDraft $drafts This cancellation's preparation and effect closure. */
	public function __construct(private CalendarDraftApproval $approval, private CancelOccurrenceDraft $drafts) {}

	/** @param string $userId Authenticated actor. @param array<string, mixed> $arguments Validated cancellation input. @return array<string, mixed> Review payload with no effects. */
	public function plan(string $userId, array $arguments): array {
		return $this->approval->preview('calendar_cancel_occurrence', $this->drafts, $arguments, $userId);
	}
}
