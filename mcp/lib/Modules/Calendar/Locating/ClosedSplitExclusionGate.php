<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;

/**
 * The exclusion gate while the exclusion snapshot is not composed into Calendar: every split is refused generically,
 * so no protected occurrence can move to a new UID before the real check exists. It never runs the native proof.
 */
final class ClosedSplitExclusionGate implements SplitExclusionGate {
	/** {@inheritDoc} */
	public function assertSplitAllowed(string $actorId, string $ownerId, string $uid, Closure $wouldMigrate): void {
		throw CalendarException::notFound();
	}
}
