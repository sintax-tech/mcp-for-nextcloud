<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\EventRuleSelection;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Events\PersonalEventQuery;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use PHPUnit\Framework\TestCase;

/** The occurrence selection retains native pointers and the original RID without asserting authorization. */
final class PersonalOccurrenceSelectionTest extends TestCase {
	/** @return void wrapping a series selection preserves its exact native URI, UID and N5 query */
	public function testWrapperRetainsTheExactBaseSelectionAndTypedRid(): void {
		$query = new PersonalEventQuery(new DateTimeImmutable('2027-03-01T00:00:00Z'), new DateTimeImmutable('2027-03-31T00:00:00Z'), 2, 10, 'exact search');
		$base = new PersonalEventSelection('shared-calendar', 'exact-object.ics', 'Exact-UID', $query);
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T09:00:00-04:00'));
		$selection = new PersonalOccurrenceSelection($base, $rid);
		self::assertInstanceOf(EventRuleSelection::class, $selection);
		self::assertSame('occurrence', $selection->family());
		self::assertSame($base, $selection->baseSelection());
		self::assertSame($base, $selection->event);
		self::assertSame($rid, $selection->rid);
		self::assertSame(['event', 'rid'], array_keys(get_object_vars($selection)), 'No owner, ORGANIZER or approval field is accepted from the client');
		self::assertSame($query, $selection->baseSelection()->query);
	}
}
