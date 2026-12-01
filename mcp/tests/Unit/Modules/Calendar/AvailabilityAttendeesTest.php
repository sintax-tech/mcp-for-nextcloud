<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\AvailabilityAttendees;
use PHPUnit\Framework\TestCase;

/** Verifies the canonical addresses shared by scheduling consumers. */
final class AvailabilityAttendeesTest extends TestCase {
	/** @return void */
	public function testNormalizesBeforeRemovingDuplicateParticipants(): void {
		self::assertSame(['bob@example.invalid', 'carla@example.invalid'], AvailabilityAttendees::normalize([' Bob@Example.Invalid ', 'mailto:bob@example.invalid', 'MAILTO:BOB@example.invalid', 'carla@example.invalid']));
	}
}
