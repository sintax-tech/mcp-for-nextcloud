<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventBuilder, EventGuestChange, ExternalGuestAdmission, InvitableGuestAccounts};
use OCA\Mcp\Modules\Calendar\Editing\OccurrenceEdit;
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceLocator, StoredEvent};
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

final class OccurrenceOrganizerReproTest extends TestCase {
	private function users(): IUserManager {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid) {
			$u = $this->createMock(IUser::class);
			$u->method('isEnabled')->willReturn(true);
			$u->method('getEMailAddress')->willReturn($uid . '@example.invalid');
			$u->method('getDisplayName')->willReturn(ucfirst($uid));
			$u->method('getUID')->willReturn($uid);
			return $u;
		});
		return $users;
	}

	private function run_(bool $withGuestChange): string {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:u1\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260301T090000Z\r\nDTEND:20260301T100000Z\r\nRRULE:FREQ=DAILY;COUNT=5\r\nSUMMARY:S\r\n"
			. "ORGANIZER;CN=Alice Custom;SCHEDULE-AGENT=SERVER:mailto:ALICE@example.invalid\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.invalid\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$stored = new StoredEvent(1, 'u1.ics', '"e"', Reader::read($ics));
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-02T09:00:00Z');
		$users = $this->users();
		$resolver = new AttendeeResolver($users);
		$change = null;
		if ($withGuestChange) {
			$search = $this->createMock(ISearch::class);
			$search->method('search')->willReturn([[], false]);
			$accounts = new InvitableGuestAccounts($search, $users);
			$grants = (new \ReflectionClass(GrantPolicy::class))->newInstanceWithoutConstructor();
			$change = new EventGuestChange($resolver, new ExternalGuestAdmission($grants, $accounts, $this->createMock(IAppConfig::class)), new EventBuilder());
		}
		$editor = new OccurrenceEdit(new EventBuilder(), new DateInput(), $resolver, $change);
		$editor->apply($stored, $selected, ['attendees' => ['carol']], 'alice', new \DateTimeImmutable('2026-01-01T00:00:00Z'));
		foreach ($stored->vcalendar->select('VEVENT') as $e) {
			if (isset($e->{'RECURRENCE-ID'})) { return $e->ORGANIZER->serialize(); }
		}
		return 'none';
	}

	public function testOrganizerOfOverride(): void {
		$legacy = "ORGANIZER;CN=Alice Custom;SCHEDULE-AGENT=SERVER:mailto:ALICE@example.invali\r\n d\r\n";
		$wired = $this->run_(true);
		fwrite(STDERR, "\n1.5.0 path: " . $legacy . "production path: " . $wired);
		self::assertSame($legacy, $wired);
	}
}
