<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventRuleSelection, PersonalEventQuery, PersonalEventSelection};
use PHPUnit\Framework\TestCase;

/** A selection is an exact native lookup request, never evidence of ACL, organizer or ownership. */
final class PersonalEventSelectionTest extends TestCase {
	/** @return void The native adapter receives the selected collection, object and bounded query without guessing. */
	public function testSelectionRetainsTheExactObjectAndWindow(): void {
		$query = new PersonalEventQuery(new DateTimeImmutable('2026-01-01Z'), new DateTimeImmutable('2026-01-02Z'));
		$selection = new PersonalEventSelection('calendar_shared_by_owner', 'exact.ics', 'uid', $query);
		self::assertInstanceOf(EventRuleSelection::class, $selection);
		self::assertSame('series', $selection->family());
		self::assertSame($selection, $selection->baseSelection());
		self::assertSame('calendar_shared_by_owner', $selection->calendarUri);
		self::assertSame('exact.ics', $selection->objectUri);
		self::assertSame('uid', $selection->uid);
		self::assertSame($query, $selection->query);
		self::assertFalse(property_exists($selection, 'owner'));
		self::assertFalse(property_exists($selection, 'organizer'));
	}

	/** @return void An empty or invalid pointer cannot become an inferred calendar/event identity. */
	public function testInvalidPointerFailsWithoutNativeLookupOrEcho(): void {
		$query = new PersonalEventQuery(new DateTimeImmutable('2026-01-01Z'), new DateTimeImmutable('2026-01-02Z'));
		foreach ([['', 'x.ics', 'uid'], ['cal', '', 'uid'], ['cal', 'x.ics', ''], ['cal', "secret\0.ics", 'uid']] as [$calendar, $object, $uid]) {
			try { new PersonalEventSelection($calendar, $object, $uid, $query); self::fail('Invalid selection accepted'); }
			catch (InvalidArgumentException $error) { self::assertStringNotContainsString('secret', $error->getMessage()); }
		}
	}
}
