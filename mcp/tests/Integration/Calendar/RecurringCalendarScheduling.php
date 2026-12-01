<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Assert;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\Exceptions\AppConfigUnknownKeyException;
use OCP\IAppConfig;
use OCP\Server;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/** Native scheduling plugins must deliver local REQUESTs independently of the server's email invitation switch. */
final class RecurringCalendarScheduling extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}
	/** @var array{exists:bool, boolean:bool, value:string|bool, lazy:bool}|null Stored native switch restored after each case. */
	private ?array $setting = null;

	/** @return void Restores the stored typed native setting even after a failed scheduling assertion. */
	public function restore(): void {
		if ($this->setting === null) { return; }
		$config = Server::get(IAppConfig::class);
		if (!$this->setting['exists']) {
			$config->deleteKey('dav', 'sendInvitations');
		} else {
			$this->storeSetting($this->setting['value']);
		}
	}

	/** @return iterable<string, array{bool, bool}> Native email configuration crossed with the caller's scheduling opt-in. */
	public static function switches(): iterable {
		yield 'email on, scheduling requested' => [true, true];
		yield 'email off, scheduling requested' => [false, true];
		yield 'email on, scheduling suppressed' => [true, false];
		yield 'email off, scheduling suppressed' => [false, false];
	}

	/**
	 * @param bool $imip Whether the server enables email invitations.
	 * @param bool $notify Whether this MCP call requests scheduling.
	 * @return void Create/update feed the native plugins; preview and suppressed calls leave the guest untouched.
	 */
	public function testSeriesCreateAndUpdateUseNativeScheduling(bool $imip, bool $notify): void {
		$scene = $this->scene;
		$guest = $scene->account();
		$dav = LoginFactory::basic($guest);
		$home = '/remote.php/dav/calendars/' . $guest . '/';
		$this->invitationSetting($imip);
		$inboxBefore = $scene->objects($home . 'inbox/', $dav);
		$personalBefore = $scene->objects($home . 'personal/', $dav);
		// A single anchor keeps all calls consistent and the series in the future when the suite runs again.
		$start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+7 days')->setTime(9, 0);
		$args = ['calendar' => $scene->calendar, 'summary' => 'Native recurring invitation',
			'start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC',
			'attendees' => [$guest], 'send_invitations' => $notify,
			'recurrence' => ['frequency' => 'DAILY', 'count' => 4], 'alarms' => [['minutesBefore' => 15]]];
		$plan = $scene->client->tool('calendar_create_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame($notify, $plan->structured()['scheduling']['requested']);
		self::assertSame($imip, $plan->structured()['scheduling']['imipEnabled']);
		self::assertSame('Invitations are handed to the CalDAV scheduling of this server; receipt of external email is not proved.',
			$plan->structured()['scheduling']['proofScope']);
		self::assertSame([], $scene->objects($scene->calendar));
		self::assertSame($inboxBefore, $scene->objects($home . 'inbox/', $dav));
		self::assertSame($personalBefore, $scene->objects($home . 'personal/', $dav));
		$created = $scene->client->write('calendar_create_event', $args);
		self::assertTrue($created->ok(), $created->describe());
		$item = $created->json();
		$uid = $item['uid'];
		$read = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($item, $read);
		$master = RecurringCalendarScene::master($read['calendar']);
		$this->assertSchedulingReceipt($item, $master, $imip, $notify);
		$inboxAfter = $scene->objects($home . 'inbox/', $dav);
		$personalAfter = $scene->objects($home . 'personal/', $dav);
		if ($notify) {
			$this->assertRequestAndGuestCopy($scene, $uid, $master, $inboxBefore, $inboxAfter, $personalAfter);
		} else {
			self::assertSame($inboxBefore, $inboxAfter);
			self::assertSame($personalBefore, $personalAfter);
		}
		if ($imip && $notify) {
			// Only the reminder changes. NC34's TipBroker calls it significant; NC35's does not. Neither branch
			// suppresses the local REQUEST, but NC35's IMipPlugin retains the prior local-delivery status.
			$major = (string)getenv('MCP_IT_NC');
			self::assertContains($major, ['34', '35']);
			$alarmArgs = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $item['etag'],
				'alarms' => [['minutesBefore' => 30]], 'send_invitations' => true];
			$alarmPlan = $scene->client->tool('calendar_update_event', $alarmArgs);
			self::assertTrue($alarmPlan->ok(), $alarmPlan->describe());
			self::assertStringContainsString('Sending and delivery are not guaranteed.', $alarmPlan->structured()['scheduling']['message']);
			self::assertSame($read['body'], $scene->get($uid)['body']);
			self::assertSame($inboxAfter, $scene->objects($home . 'inbox/', $dav));
			self::assertSame($personalAfter, $scene->objects($home . 'personal/', $dav));
			$alarmReply = $scene->client->write('calendar_update_event', $alarmArgs);
			self::assertTrue($alarmReply->ok(), $alarmReply->describe());
			$item = $alarmReply->json();
			$read = $scene->get($uid);
			$alarmMaster = RecurringCalendarScene::master($read['calendar']);
			self::assertSame('-PT30M', (string)$alarmMaster->VALARM->TRIGGER);
			$this->assertSchedulingReceipt($item, $alarmMaster, true, true, $major === '34');
			self::assertSame('invitation delivered to Nextcloud scheduling', $item['scheduling']['message']);
			$inboxAlarm = $scene->objects($home . 'inbox/', $dav);
			$personalAlarm = $scene->objects($home . 'personal/', $dav);
			$this->assertRequestAndGuestCopy($scene, $uid, $alarmMaster, $inboxAfter, $inboxAlarm, $personalAlarm);
			$inboxAfter = $inboxAlarm;
			$personalAfter = $personalAlarm;
		}
		$update = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $item['etag'], 'end' => $start->modify('+90 minutes')->format(DATE_ATOM),
			'recurrence' => ['frequency' => 'DAILY', 'count' => 5], 'send_invitations' => $notify];
		$plan = $scene->client->tool('calendar_update_event', $update);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame($read['body'], $scene->get($uid)['body']);
		self::assertSame($inboxAfter, $scene->objects($home . 'inbox/', $dav));
		self::assertSame($personalAfter, $scene->objects($home . 'personal/', $dav));
		$updated = $scene->client->write('calendar_update_event', $update);
		self::assertTrue($updated->ok(), $updated->describe());
		$read = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($updated->json(), $read);
		$master = RecurringCalendarScene::master($read['calendar']);
		$this->assertSchedulingReceipt($updated->json(), $master, $imip, $notify);
		$inboxFinal = $scene->objects($home . 'inbox/', $dav);
		$personalFinal = $scene->objects($home . 'personal/', $dav);
		if ($notify) {
			$this->assertRequestAndGuestCopy($scene, $uid, $master, $inboxAfter, $inboxFinal, $personalFinal);
		} else {
			self::assertSame($inboxAfter, $inboxFinal);
			self::assertSame($personalAfter, $personalFinal);
		}
		// A suppressed edit of a previously scheduled object must not attribute its old status to a new delivery.
		if ($notify) {
			$suppressed = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid,
				'end' => $start->modify('+2 hours')->format(DATE_ATOM), 'send_invitations' => false]);
			self::assertTrue($suppressed->ok(), $suppressed->describe());
			self::assertNull($suppressed->json()['scheduling']['participants'][0]['scheduleStatus']);
			self::assertSame($inboxFinal, $scene->objects($home . 'inbox/', $dav));
			self::assertSame($personalFinal, $scene->objects($home . 'personal/', $dav));
		}
	}

	/**
	 * @param array<string, mixed> $item MCP receipt.
	 * @param VEvent $master Independent owner GET after native plugin rewriting.
	 * @param bool $imip Configured email switch, which is not a delivery claim.
	 * @param bool $notify Caller's scheduling opt-in.
	 * @param bool $significant Whether this change is significant according to this pinned server's TipBroker.
	 * @return void The receipt reports precisely the stored scheduler parameter, never a proposal or prior delivery.
	 */
	private function assertSchedulingReceipt(array $item, VEvent $master, bool $imip, bool $notify, bool $significant = true): void {
		self::assertSame($notify, $item['scheduling']['requested']);
		self::assertSame($imip, $item['scheduling']['imipEnabled']);
		self::assertCount(1, $item['scheduling']['participants']);
		self::assertSame((string)$master->ATTENDEE, $item['scheduling']['participants'][0]['email']);
		$status = $notify ? (string)$master->ATTENDEE['SCHEDULE-STATUS'] : null;
		self::assertSame($status, $item['scheduling']['participants'][0]['scheduleStatus']);
		if ($notify) {
			// Nextcloud's IMipPlugin runs at 120, after local delivery at 100, and can replace its 1.2 status.
			// Significant writes reach its mail attempt: success reports 1.1, a failed attempt reports 5.0.
			// Local delivery is independently proved by the inbox REQUEST and recipient copy, never by this code alone.
			$code = explode(';', $status, 2)[0];
			$imip && $significant ? self::assertContains($code, ['1.1', '5.0'], 'The native IMipPlugin must overwrite local delivery status')
				: self::assertSame('1.2', $code, 'With IMip disabled or the change insignificant, local delivery status remains');
		}
	}

	/**
	 * @param RecurringCalendarScene $scene Disposable owner identity.
	 * @param string $uid Written series UID.
	 * @param VEvent $master Owner's post-plugin readback.
	 * @param array<string, string> $before Inbox before this one write.
	 * @param array<string, string> $after Inbox after this one write.
	 * @param array<string, string> $personal Guest's personal calendar read over authenticated DAV.
	 * @return void Exactly one native REQUEST carries the series and the guest copy has the same timing and repetition.
	 */
	private function assertRequestAndGuestCopy(RecurringCalendarScene $scene, string $uid, VEvent $master, array $before, array $after, array $personal): void {
		$new = array_values(array_diff_key($after, $before));
		self::assertCount(1, $new, 'Exactly one new local scheduling message for this write');
		$request = Reader::read($new[0]);
		self::assertSame('REQUEST', (string)$request->METHOD);
		self::assertCount(1, $request->select('VEVENT'));
		self::assertSame($uid, (string)$request->VEVENT->UID);
		self::assertSame('mailto:' . $scene->owner . '@example.invalid', (string)$request->VEVENT->ORGANIZER);
		$copies = [];
		foreach ($personal as $ics) {
			$calendar = Reader::read($ics);
			if ((string)$calendar->VEVENT->UID === $uid) { $copies[] = $calendar->VEVENT; }
		}
		self::assertCount(1, $copies);
		foreach ([$request->VEVENT, $copies[0]] as $event) {
			foreach (['DTSTART', 'DTEND', 'RRULE', 'SUMMARY', 'UID', 'SEQUENCE'] as $name) {
				self::assertSame($master->$name->serialize(), $event->$name->serialize(), $name . ' survives native scheduling');
			}
			self::assertSame((string)$master->ATTENDEE, (string)$event->ATTENDEE);
			self::assertSame('NEEDS-ACTION', (string)$event->ATTENDEE['PARTSTAT']);
			self::assertFalse(isset($event->{'RECURRENCE-ID'}), 'This is the whole series, not an occurrence');
			self::assertFalse(isset($event->VALARM), 'Native Nextcloud strips organizer reminders for the recipient');
		}
	}

	/**
	 * @param bool $enabled Desired native sendInvitations value.
	 * @return void Captures presence, type, value and laziness before changing the switch through its typed API.
	 */
	private function invitationSetting(bool $enabled): void {
		$config = Server::get(IAppConfig::class);
		$exists = $config->hasKey('dav', 'sendInvitations', null);
		try { $boolean = ($config->getValueType('dav', 'sendInvitations', null) & IAppConfig::VALUE_BOOL) !== 0; }
		catch (AppConfigUnknownKeyException) { $boolean = false; }
		$lazy = $exists && $config->isLazy('dav', 'sendInvitations');
		$value = $boolean ? $config->getValueBool('dav', 'sendInvitations', true, $lazy)
			: $config->getValueString('dav', 'sendInvitations', 'yes', $lazy);
		$this->setting = compact('exists', 'boolean', 'value', 'lazy');
		$this->storeSetting($boolean ? $enabled : ($enabled ? 'yes' : 'no'));
	}

	/**
	 * @param string|bool $value Native value in its original type.
	 * @return void Uses the same type and lazy flag when setting and restoring the switch.
	 */
	private function storeSetting(string|bool $value): void {
		$config = Server::get(IAppConfig::class);
		is_bool($value) ? $config->setValueBool('dav', 'sendInvitations', $value, $this->setting['lazy'])
			: $config->setValueString('dav', 'sendInvitations', $value, $this->setting['lazy']);
	}
}
