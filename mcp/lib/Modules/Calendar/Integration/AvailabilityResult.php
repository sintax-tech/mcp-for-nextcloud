<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCP\Calendar\IAvailabilityResult;

/** Immutable projection of one native VFREEBUSY response, with no event content. */
final class AvailabilityResult implements IAvailabilityResult {
	/** @param string $email Response recipient. @param bool $available Native isFree verdict.
	 * @param list<array{int,int}>|null $busyPeriods Native actor intervals, or null when detailed evidence was unavailable.
	 */
	public function __construct(private string $email, private bool $available, public readonly ?array $busyPeriods = null) {}

	/** @return string recipient exactly as reported by the native response */
	public function getAttendeeEmail(): string { return $this->email; }

	/** @return bool whether the entire requested interval is free */
	public function isAvailable(): bool { return $this->available; }
}
