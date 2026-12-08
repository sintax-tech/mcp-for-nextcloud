<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\{CalendarNativeTimezone, DavCalendarStore};
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Floating recurrence identity uses native collection metadata, while the published Calendar projection stays unchanged. */
final class CalendarNativeTimezoneTest extends TestCase {
	/** @return void Existing native test double, not a production replacement backend. */
	public static function setUpBeforeClass(): void { require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php'; }

	/** @return void Native metadata survives the adapter/resolver and does not become an extra published field. */
	public function testNativeTimezoneReachesTheInternalCalendarOnly(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->method('getCalendarsForUser')->with('principals/users/alice')->willReturn([[
			'id' => 1, 'uri' => 'shared', 'principaluri' => 'principals/users/alice', '{http://owncloud.org/ns}owner-principal' => 'principals/users/bob',
			'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => $this->property(),
		]]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($backend);
		$calendar = (new CalendarAccess(new DavCalendarStore($container)))->visible('alice')[0];
		self::assertSame('bob', $calendar->ownerId);
		self::assertSame('America/Sao_Paulo', $calendar->resolveTimezone(true)->getName());
		self::assertArrayNotHasKey('timezone', $calendar->toArray());
		self::assertSame('UTC', CalendarNativeTimezone::fromProperty(null)->getName());
	}

	/** @return void An imported unknown TZID cannot break collection enumeration, Activity candidates or inbox owner lookup. */
	public function testUnknownTimezoneDoesNotBreakNativeCollectionDiscovery(): void {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$backend->method('getCalendarsForUser')->willReturn([[
			'id' => 1, 'uri' => 'imported', 'principaluri' => 'principals/users/alice',
			'{urn:ietf:params:xml:ns:caldav}calendar-timezone' => str_replace('America/Sao_Paulo', 'Private/Unknown', $this->property()),
		]]);
		$container = $this->createMock(ContainerInterface::class); $container->method('get')->willReturn($backend);
		$calendars = (new CalendarAccess(new DavCalendarStore($container)))->visible('alice');
		self::assertCount(1, $calendars);
		self::assertSame('imported', $calendars[0]->toArray()['uri']);
		self::assertSame('UTC', $calendars[0]->resolveTimezone(false)->getName());
	}

	/** @return void Malformed metadata is unavailable rather than a silent UTC fallback with incorrect RID equality. */
	public function testInvalidNativeTimezoneFailsClosedWithoutRawData(): void {
		foreach (['', 'PRIVATE INVALID TIMEZONE', 42, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n"] as $value) {
			try { CalendarNativeTimezone::fromProperty($value); self::fail('Invalid native timezone became UTC'); }
			catch (PolicyUnavailable $error) {
				self::assertNull($error->getPrevious());
				self::assertStringNotContainsString('PRIVATE', $error->getMessage());
			}
		}
	}

	/** @return string Native collection's VCALENDAR timezone property; not a client-provided zone. */
	private function property(): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTIMEZONE\r\nTZID:America/Sao_Paulo\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";
	}
}
