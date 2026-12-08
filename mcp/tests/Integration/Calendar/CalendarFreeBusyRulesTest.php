<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\AvailabilityPropertyAccess;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAVACL\ACLTrait;
use Sabre\DAVACL\IACL;
use Sabre\DAVACL\Plugin;

/** NC34/35 native reference comparisons for cross-user timezone rules, event kinds and denied properties. */
final class CalendarFreeBusyRulesTest extends IntegrationTestCase {
	/** Owned native scene, always cleaned after a failed comparison. */
	private ?FreeBusyScene $scene = null;

	/** @return void remove only the accounts and switch owned by this test */
	protected function tearDown(): void {
		$this->scene?->close();
		parent::tearDown();
	}

	/** @return iterable<string,array{string,bool}> busy, tentative and transparent event semantics */
	public static function events(): iterable {
		yield 'BUSY' => ["STATUS:CONFIRMED\r\n", false];
		yield 'TENTATIVE' => ["STATUS:TENTATIVE\r\n", false];
		yield 'FREE' => ["STATUS:CONFIRMED\r\nTRANSP:TRANSPARENT\r\n", true];
	}

	/** @param string $properties native event properties @param bool $free expected native result @return void */
	#[DataProvider('events')]
	public function testEventKindsPreserveNativeVerdictsAndEventBytes(string $properties, bool $free): void {
		$this->scene = new FreeBusyScene();
		$before = $this->scene->event($properties);
		$this->scene->compare('2027-03-15T10:00:00-04:00', '2027-03-15T11:00:00-04:00', $free);
		self::assertSame($before, $this->scene->eventBytes());
	}

	/** @return void native absence scheduling produces a busy calendar object without exposing its message */
	public function testNativeAbsenceIsBusyForAnotherOrganizer(): void {
		$this->scene = new FreeBusyScene();
		$this->scene->absence();
		$this->scene->compare('2027-03-15T14:00:00Z', '2027-03-15T15:00:00Z', false);
	}

	/** @return iterable<string,array{string,string,bool}> same daily local hours across the spring DST transition */
	public static function windows(): iterable {
		yield 'before DST, before work' => ['2027-03-12T13:00:00Z', '2027-03-12T14:00:00Z', false];
		yield 'before DST, inside work' => ['2027-03-12T14:00:00Z', '2027-03-12T15:00:00Z', true];
		yield 'after DST, inside work' => ['2027-03-15T13:00:00Z', '2027-03-15T14:00:00Z', true];
		yield 'same after DST instant in offset' => ['2027-03-15T09:00:00-04:00', '2027-03-15T10:00:00-04:00', true];
		yield 'after DST, after work' => ['2027-03-15T21:00:00Z', '2027-03-15T22:00:00Z', false];
	}

	/** @param string $start explicit start @param string $end explicit end @param bool $free native expected verdict @return void */
	#[DataProvider('windows')]
	public function testPublishedWorkHoursFollowNativeTzidAndDst(string $start, string $end, bool $free): void {
		$this->scene = new FreeBusyScene();
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//DST rules//EN\r\n"
			. "BEGIN:VTIMEZONE\r\nTZID:America/New_York\r\nBEGIN:STANDARD\r\nDTSTART:19701101T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU\r\nTZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:19700308T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU\r\nTZOFFSETFROM:-0500\r\nTZOFFSETTO:-0400\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
			. "BEGIN:VAVAILABILITY\r\nUID:mcp-dst-hours\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270301T000000Z\r\nDTEND:20270401T000000Z\r\nBUSYTYPE:BUSY-UNAVAILABLE\r\nBEGIN:AVAILABLE\r\nUID:mcp-dst-day\r\nDTSTAMP:20270101T000000Z\r\nDTSTART;TZID=America/New_York:20270301T090000\r\nDTEND;TZID=America/New_York:20270301T170000\r\nRRULE:FREQ=DAILY\r\nEND:AVAILABLE\r\nEND:VAVAILABILITY\r\nEND:VCALENDAR\r\n";
		$this->scene->hours($ics);
		$this->scene->compare($start, $end, $free);
	}

	/** @return void native ACL refusal must occur before a missing-property response on both installed pins */
	public function testDeniedPropertyUsesRealNativeAclAndNeverBecomesMissing(): void {
		// The default inbox grants authenticated read. This test-only node represents a stricter native ACL.
		$node = new class('inbox') extends SimpleCollection implements IACL {
			use ACLTrait;
			/** @return array no privilege is granted to any actor */
			public function getACL() { return []; }
		};
		$server = new Server(new SimpleCollection('', [$node]));
		$auth = new \OCA\DAV\CalDAV\Auth\CustomPrincipalPlugin();
		$auth->setCurrentPrincipal('principals/users/mcp-it-denied-actor');
		$server->addPlugin($auth);
		$server->addPlugin(new Plugin());
		(new AvailabilityPropertyAccess())->install($server);
		self::assertFalse($server->getPlugin('acl')->checkPrivileges('inbox', '{DAV:}read', Plugin::R_PARENT, false));
		$this->expectException(Forbidden::class);
		$server->getProperties('inbox', [AvailabilityPropertyAccess::PROPERTY]);
	}
}
