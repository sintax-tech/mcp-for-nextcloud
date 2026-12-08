<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Modules\Calendar\Approval\CalendarDraftApproval;

/** Confirmed single-occurrence cancellation, re-prepared at the effect boundary. */
final class CancelOccurrenceHandler {
	/** @param CalendarDraftApproval $approval Existing stateless confirmation. @param CancelOccurrenceDraft $drafts This cancellation's preparation and effect closure. */
	public function __construct(private CalendarDraftApproval $approval, private CancelOccurrenceDraft $drafts) {}

	/** @param string $userId Authenticated actor. @param array<string, mixed> $arguments Validated cancellation input. @return array<string, mixed> Confirmed result or safe domain refusal. */
	public function handle(string $userId, array $arguments): array {
		return \OCA\Mcp\Modules\Calendar\Failures\CalendarFailures::run(fn (): array => $this->approval->execute($this->drafts, $arguments, $userId));
	}
}
