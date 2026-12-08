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
	/** @param string $email response recipient @param bool $available native isFree verdict */
	public function __construct(private string $email, private bool $available) {}

	/** @return string recipient exactly as reported by the native response */
	public function getAttendeeEmail(): string { return $this->email; }

	/** @return bool whether the entire requested interval is free */
	public function isAvailable(): bool { return $this->available; }
}
