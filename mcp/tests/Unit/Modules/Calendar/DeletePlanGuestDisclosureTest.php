<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Calendar;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure;
use OCA\Mcp\Platform\Dav\Calendar;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;
final class DeletePlanGuestDisclosureTest extends TestCase {
	public function testDeletePlanWithoutGrant(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:u1\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260301T090000Z\r\nDTEND:20260301T100000Z\r\nSUMMARY:S\r\nORGANIZER:mailto:alice@example.invalid\r\nATTENDEE:mailto:guest@outside.example\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$search = $this->createMock(ISearch::class);
		$search->expects(self::never())->method('search')->willReturn([[], false]);
		$grants = $this->createMock(GrantPolicy::class);
		$g = new GuestDisclosure($grants, new InvitableGuestAccounts($search, $this->createMock(IUserManager::class)));
		$cal = (new \ReflectionClass(Calendar::class))->newInstanceWithoutConstructor();
		$p = new PreparedCalendarWrite($cal, null, new StoredEvent(1, 'u1.ics', '"e"', Reader::read($ics)), null, fn () => []);
		$plan = $g->plan($p, 'alice', false, false);
		
		self::assertSame([], $plan);
	}
}
