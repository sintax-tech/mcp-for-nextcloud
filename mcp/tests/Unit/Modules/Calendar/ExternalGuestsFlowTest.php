<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;

/** Email guests through the normal plan, confirmation and native write ports. */
final class ExternalGuestsFlowTest extends CalendarTestCase {
	protected bool $externalGuestsGranted = true;

	/** @return array<string,mixed> Ordinary create with one external guest. */
	private function args(): array {
		return ['calendar' => self::PERSONAL, 'summary' => 'Meeting', 'start' => '2026-12-01', 'end' => '2026-12-02', 'allDay' => true,
			'external_guests' => ['outside@example.net']];
	}

	/** @return void Plans and native readback disclose the external boundary and scheduling suppression. */
	public function testSuppressedExternalGuestsAreSavedAndDisclosed(): void {
		$this->sendInvitations = 'no';
		$plan = $this->module->preview('calendar_create_event', $this->args(), 'alice');
		self::assertSame('external', $plan['guestDisclosure']['participants'][0]['kind']);
		self::assertNotSame('', $plan['guestDisclosure']['message']);
		self::assertSame([], $this->availabilityAsked, 'External addresses must never reach native account availability');
		self::assertSame([], $plan['sharedCalendars']);
		$this->assertNoWrites();
		$result = self::json($this->registry->call('calendar_create_event', $this->args() + ['confirm' => true], 'alice'));
		self::assertFalse($result['scheduling']['requested']);
		self::assertSame('external', $result['scheduling']['guestDisclosure']['participants'][0]['kind']);
		self::assertFalse($result['scheduling']['guestDisclosure']['notificationDeliveryVerified']);
		self::assertCount(1, $this->dav->calls);
		$uid = $result['uid'];
		$raw = str_replace("\r\n ", '', $this->store->objects[1][$uid . '.ics']['data']);
		foreach (['CUTYPE=INDIVIDUAL', 'ROLE=REQ-PARTICIPANT', 'PARTSTAT=NEEDS-ACTION', 'RSVP=TRUE', 'mailto:outside@example.net'] as $part) {
			self::assertStringContainsString($part, $raw);
		}
	}

	/** @return void iMIP disabled prevents a requested external email before any DAV write. */
	public function testRequestedExternalInvitationsRequireImip(): void {
		$this->sendInvitations = 'no';
		$this->expectException(CalendarArgumentException::class);
		try {
			$this->module->preview('calendar_create_event', $this->args() + ['send_invitations' => true], 'alice');
		} finally {
			$this->assertNoWrites();
		}
	}

	/** @return void Argument grants refuse before validating the new list, for previews and confirmations. */
	public function testMissingPermissionRetainsInvalidParamsContract(): void {
		$this->externalGuestsGranted = false;
		foreach ([false, true] as $confirm) {
			$result = $this->registry->call('calendar_create_event', $this->args() + ['confirm' => $confirm], 'alice');
			self::assertTrue($result['isError']);
			self::assertStringContainsString('calendar.external_guests', $result['content'][0]['text']);
			$invalid = $this->args();
			$invalid['external_guests'] = 42;
			$refused = $this->registry->call('calendar_create_event', $invalid + ['confirm' => $confirm], 'alice');
			self::assertSame($result, $refused);
		}
		$this->assertNoWrites();
	}

	/** @return void Readback and plan classify internal accounts alongside external addresses. */
	public function testInternalAccountEmailWinsAndUpdateSendsOnce(): void {
		$args = $this->args();
		$args['attendees'] = ['bob'];
		$result = self::json($this->registry->call('calendar_create_event', $args + ['confirm' => true, 'send_invitations' => true], 'alice'));
		self::assertSame(['internal', 'external'], array_column($result['scheduling']['guestDisclosure']['participants'], 'kind'));
		$edit = ['calendar' => self::PERSONAL, 'uid' => $result['uid'], 'attendees' => ['bob'], 'external_guests' => ['mailto:other@example.net'], 'send_invitations' => true];
		$plan = $this->module->preview('calendar_update_event', $edit, 'alice');
		self::assertSame(['internal', 'external'], array_column($plan['guestDisclosure']['participants'], 'kind'));
		$updated = self::json($this->registry->call('calendar_update_event', $edit + ['confirm' => true], 'alice'));
		self::assertSame(['bob@example.invalid', 'other@example.net'], array_column($updated['scheduling']['guestDisclosure']['participants'], 'email'));
		self::assertCount(2, $this->dav->calls);
	}
	/** @return void Attendees retains full replacement and the plan names every removed external guest. */
	public function testAttendeesReplacesAllAndListsRemovedExternals(): void {
		$result = self::json($this->registry->call('calendar_create_event', $this->args() + ['confirm' => true], 'alice'));
		$edit = ['calendar'=>self::PERSONAL,'uid'=>$result['uid'],'attendees'=>['bob']];
		$plan = $this->module->preview('calendar_update_event', $edit, 'alice');
		self::assertSame(['outside@example.net'], $plan['removedGuests']);
		$updated = self::json($this->registry->call('calendar_update_event', $edit + ['confirm'=>true], 'alice'));
		self::assertArrayNotHasKey('guestDisclosure', $updated['scheduling']);
		$raw = $this->store->objects[1][$result['uid'] . '.ics']['data'];
		self::assertStringNotContainsString('outside@example.net', $raw);
		self::assertStringContainsString('bob@example.invalid', $raw);
	}

	/** @return void Both arguments compose in order, and clearing only externals keeps internal attendees. */
	public function testBothListsComposeAndExternalClearPreservesAccounts(): void {
		$args = $this->args() + ['attendees'=>['bob']];
		$result = self::json($this->registry->call('calendar_create_event', $args + ['confirm'=>true], 'alice'));
		$edit = ['calendar'=>self::PERSONAL,'uid'=>$result['uid'],'attendees'=>['bob'],'external_guests'=>[]];
		$plan = $this->module->preview('calendar_update_event', $edit, 'alice');
		self::assertSame(['outside@example.net'], $plan['removedGuests']);
		$updated = self::json($this->registry->call('calendar_update_event', $edit + ['confirm'=>true], 'alice'));
		self::assertSame([['email'=>'bob@example.invalid','kind'=>'internal']], $updated['scheduling']['guestDisclosure']['participants']);
	}

	/** @return void An invisible account and a missing address yield equivalent plans, without account names. */
	public function testHiddenAndMissingEmailPlansHaveIdenticalEnvelopes(): void {
		$this->hiddenGuestAccounts = ['bob'];
		$hidden = $this->args();
		$hidden['external_guests'] = ['bob@example.invalid'];
		$missing = $this->args();
		$missing['external_guests'] = ['missing@example.invalid'];
		$hiddenPlan = $this->module->preview('calendar_create_event', $hidden, 'alice');
		$missingPlan = $this->module->preview('calendar_create_event', $missing, 'alice');
		$normalized = str_replace('bob@example.invalid', 'missing@example.invalid', json_encode($hiddenPlan, JSON_THROW_ON_ERROR));
		self::assertSame(json_encode($missingPlan, JSON_THROW_ON_ERROR), $normalized);
	}

	/** @return void A known UID plus its hidden email cannot bypass cross-list duplicate rejection. */
	public function testDuplicatesAcrossInternalAndExternalListsAreRefused(): void {
		$this->hiddenGuestAccounts = ['bob'];
		$args = $this->args();
		$args['attendees'] = ['bob'];
		$args['external_guests'] = ['bob@example.invalid'];
		$this->expectException(CalendarArgumentException::class);
		try { $this->module->preview('calendar_create_event', $args, 'alice'); }
		finally { $this->assertNoWrites(); }
	}
	/** @return void A partial external update never classifies or removes a hidden account previously admitted by UID. */
	public function testPartialUpdateRequiresExplicitInternalList(): void {
		$this->hiddenGuestAccounts = ['bob'];
		$result = self::json($this->registry->call('calendar_create_event', $this->args() + ['attendees'=>['bob'], 'confirm'=>true], 'alice'));
		$before = $this->store->objects[1][$result['uid'] . '.ics']['data'];
		$this->expectException(CalendarArgumentException::class);
		try {
			$this->registry->call('calendar_update_event', ['calendar'=>self::PERSONAL,'uid'=>$result['uid'],'external_guests'=>[], 'confirm'=>true], 'alice');
		} finally {
			self::assertSame($before, $this->store->objects[1][$result['uid'] . '.ics']['data']);
			self::assertCount(1, $this->dav->calls);
		}

	}

	/** @return void Adding an external address does not hide the shared-calendar warning for internal guests. */
	public function testExternalGuestDoesNotHideInternalWarningsForAnInvisibleUid(): void {
		$this->hiddenGuestAccounts = ['bob'];
		$this->busyEmails = ['bob@example.invalid'];
		$plan = $this->module->preview('calendar_create_event', array_replace($this->args(), ['attendees' => ['bob'], 'external_guests' => ['MAILTO:OUTSIDE@example.net']]), 'alice');
		self::assertContains('calendarNotShared', array_column($plan['warnings'], 'type'));
		self::assertContains('busy', array_column($plan['warnings'], 'type'));
		self::assertStringContainsString('outside@example.net', implode(' ', array_column($plan['warnings'], 'message')));
		$this->assertNoWrites();
	}

}
