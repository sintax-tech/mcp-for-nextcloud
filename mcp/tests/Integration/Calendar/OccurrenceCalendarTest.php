<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient};
use OCP\Server;
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Reader;

/** One-occurrence updates through the public tool, independent CalDAV GET/REPORT, and native attendee reply processing. */
#[Group('calendar')]
final class OccurrenceCalendarTest extends IntegrationTestCase {
	/** Fixture assigned before setup can fail; owns every account and collection it creates. */
	private ?RecurringCalendarScene $scene = null;

	/** @return void Disposable owner with explicitly granted occurrence editing, never an upgrade/default grant. */
	protected function setUp(): void {
		parent::setUp();
		$this->scene = new RecurringCalendarScene();
		$this->scene->open();
		Server::get(GrantPolicy::class)->setGrant($this->scene->owner, 'calendar', 'occurrence.edit', true);
	}

	/** @return void Removes only this case's accounts and restores the global service switch. */
	protected function tearDown(): void {
		try { $this->scene?->close(); } finally { parent::tearDown(); }
	}

	/** @return iterable<string, array{bool}> Native DATE and TZID DATE-TIME crossing the Berlin DST transition. */
	public static function types(): iterable {
		yield 'DATE' => [true];
		yield 'TZID across DST' => [false];
	}

	/** @param bool $allDay Native value type. @return void One conditional PUT preserves other bytes and returns the moved occurrence observed by GET and REPORT. */
	#[DataProvider('types')]
	public function testNativeOccurrenceUpdatePreservesMasterAndOtherOverride(bool $allDay): void {
		$scene = $this->scene;
		$before = $scene->seed('isolated', self::series($allDay));
		$id = $allDay ? '2026-03-30' : '2026-03-30T07:00:00Z';
		$args = ['calendar' => $scene->calendar, 'uid' => 'isolated', 'recurrenceId' => $id, 'etag' => $before['etag'],
			'start' => $allDay ? '2026-04-02' : '2026-04-02T14:00:00Z',
			'end' => $allDay ? '2026-04-03' : '2026-04-02T15:00:00Z', 'summary' => 'One native occurrence',
			'description' => 'Only the selected instance', 'location' => 'New room', 'alarms' => [['minutesBefore' => 20]]];
		$plan = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame($id, $plan->structured()['recurrenceId']);
		self::assertSame('occurrence', $plan->structured()['alarmChange']['scope']);
		self::assertSame($before['body'], $scene->get('isolated')['body']);
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get('isolated');
		$item = $reply->json();
		self::assertSame('isolated', $item['uid']);
		self::assertSame($id, $item['recurrenceId']);
		self::assertSame(trim($after['etag'], '"'), trim($item['etag'], '"'));
		self::assertSame('applied', $item['occurrenceReceipt']['status']);
		self::assertTrue($item['occurrenceReceipt']['otherComponentsUnchanged']);
		self::assertSame(self::block($before['body'], null), self::block($after['body'], null));
		self::assertSame(self::block($before['body'], 'X-CLIENT:external'), self::block($after['body'], 'X-CLIENT:external'));
		self::assertCount(3, $after['calendar']->select('VEVENT'));
		$changed = self::selected($after['calendar'], $id);
		self::assertSame('One native occurrence', (string)$changed->SUMMARY);
		self::assertSame('Only the selected instance', (string)$changed->DESCRIPTION);
		self::assertSame('New room', (string)$changed->LOCATION);
		self::assertSame($allDay ? 'RECURRENCE-ID;VALUE=DATE:20260330' . "\r\n" : 'RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000' . "\r\n",
			$changed->{'RECURRENCE-ID'}->serialize());
		self::assertSame([$allDay ? '2026-04-02' : '2026-04-02T14:00:00+00:00'], $scene->expanded('isolated', '20260402T000000Z', '20260403T000000Z'));
		$list = $scene->client->tool('calendar_list_events', ['calendar' => $scene->calendar, 'from' => '2026-03-16', 'to' => '2026-04-04']);
		self::assertTrue($list->ok(), $list->describe());
		$items = array_values(array_filter($list->json(), static fn (array $row): bool => ($row['recurrenceId'] ?? null) === $id));
		self::assertCount(1, $items);
		self::assertSame($item['start'], $items[0]['start']);
		self::assertTrue($items[0]['exception']);
	}

	/** @return void A UTC-equivalent imported RID before the master is updated twice without creating another exception. */
	public function testExistingMovedOverrideIsNotDuplicated(): void {
		$scene = $this->scene;
		$events = str_replace('RECURRENCE-ID;TZID=Europe/Berlin:20260323T090000', 'RECURRENCE-ID:20260323T080000Z', self::series(false));
		preg_match_all('/BEGIN:VEVENT\n.*?END:VEVENT/s', $events, $blocks);
		$before = $scene->seed('existing', implode("\n", array_reverse($blocks[0])));
		$args = ['calendar' => $scene->calendar, 'uid' => 'existing', 'recurrenceId' => '2026-03-23T09:00:00+01:00', 'summary' => 'Changed existing'];
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$second = $scene->client->write('calendar_update_event', array_replace($args, ['recurrenceId' => '2026-03-23T08:00:00Z',
			'location' => 'Second edit', 'etag' => $reply->json()['etag']]));
		self::assertTrue($second->ok(), $second->describe());
		$after = $scene->get('existing');
		self::assertCount(2, $after['calendar']->select('VEVENT'));
		self::assertSame(self::block($before['body'], null), self::block($after['body'], null));
		$changed = self::selected($after['calendar'], '2026-03-23T08:00:00Z');
		self::assertSame('Changed existing', (string)$changed->SUMMARY);
		self::assertSame('Second edit', (string)$changed->LOCATION);
		self::assertSame('external', (string)$changed->{'X-CLIENT'});
		self::assertSame('20260324T110000Z', $changed->DTSTART->getValue());
	}

	/** @return void Revocation after a preview blocks confirmation; missing permission also precedes invalid selector validation. */
	public function testNewGrantIsRequiredAgainAfterPreview(): void {
		$scene = $this->scene;
		$before = $scene->seed('revoked', self::series(false));
		$args = ['calendar' => $scene->calendar, 'uid' => 'revoked', 'recurrenceId' => '2026-03-30T07:00:00Z', 'summary' => 'Must not write'];
		$plan = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		Server::get(GrantPolicy::class)->setGrant($scene->owner, 'calendar', 'occurrence.edit', false);
		$reason = 'The recurrenceId argument needs the calendar.occurrence.edit permission of this app, which is not granted to you.';
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_update_event', $args), $reason, true);
		RecurringCalendarScene::assertRefused($scene->client->tool('calendar_update_event', array_replace($args, ['recurrenceId' => 'invalid'])), $reason, true);
		self::assertSame($before['body'], $scene->get('revoked')['body']);
		self::assertSame($before['etag'], $scene->get('revoked')['etag']);
	}

	/** @return iterable<string, array{bool}> Native replies with a newly materialized or already delivered exception. */
	public static function replyPaths(): iterable {
		yield 'new exception' => [false];
		yield 'existing exception after organizer REQUEST' => [true];
	}

	/** @param bool $existing Whether an organizer update first delivers an exception. @return void REQUEST and REPLY preserve the selected original identity through native CalDAV plugins. */
	#[DataProvider('replyPaths')]
	public function testGuestReplyUpdatesOnlyTheOrganizersSelectedInstance(bool $existing): void {
		$scene = $this->scene;
		$guest = $scene->account();
		Server::get(GrantPolicy::class)->setGrant($guest, 'calendar', 'occurrence.edit', true);
		$start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+7 days')->setTime(9, 0);
		$created = $scene->client->write('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Native occurrence RSVP',
			'start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC',
			'recurrence' => ['frequency' => 'DAILY', 'count' => 3], 'attendees' => [$guest], 'send_invitations' => true]);
		self::assertTrue($created->ok(), $created->describe());
		$uid = $created->json()['uid'];
		$guestDav = LoginFactory::basic($guest);
		$personal = '/remote.php/dav/calendars/' . $guest . '/personal/';
		$copies = array_filter($scene->objects($personal, $guestDav), static fn (string $ics): bool => (string)Reader::read($ics)->VEVENT->UID === $uid);
		self::assertCount(1, $copies);
		$guestUri = array_key_first($copies);
		$id = $start->modify('+1 day')->format('Y-m-d\TH:i:s\Z');
		if ($existing) {
			$inbox = '/remote.php/dav/calendars/' . $guest . '/inbox/';
			$beforeInbox = $scene->objects($inbox, $guestDav);
			$ownerUpdate = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid,
				'recurrenceId' => $id, 'summary' => 'Organizer changed this occurrence', 'send_invitations' => true]);
			self::assertTrue($ownerUpdate->ok(), $ownerUpdate->describe());
			$messages = array_values(array_diff_key($scene->objects($inbox, $guestDav), $beforeInbox));
			self::assertCount(1, $messages);
			$request = Reader::read($messages[0]);
			self::assertSame('REQUEST', (string)$request->METHOD);
			$requested = self::selected($request, $id);
			$ownerInstance = self::selected($scene->get($uid)['calendar'], $id);
			foreach (['UID', 'RECURRENCE-ID', 'DTSTART', 'DTEND', 'SUMMARY', 'SEQUENCE'] as $name) {
				self::assertSame($ownerInstance->$name->serialize(), $requested->$name->serialize());
			}
			$copies = array_filter($scene->objects($personal, $guestDav), static fn (string $ics): bool => (string)Reader::read($ics)->VEVENT->UID === $uid);
			self::assertCount(1, $copies);
			$guestUri = array_key_first($copies);
			self::assertSame('Organizer changed this occurrence', (string)self::selected(Reader::read($copies[$guestUri]), $id)->SUMMARY);
		}
		$client = new McpClient(LoginFactory::bearer($guest));
		$args = ['calendar' => $personal, 'uid' => $uid, 'recurrenceId' => $id, 'participationStatus' => 'ACCEPTED', 'send_invitations' => true];
		$plan = $client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame('ACCEPTED', $plan->structured()['participationStatusChange']['after']);
		self::assertSame($copies[$guestUri], $scene->request('GET', $guestUri, null, [], $guestDav)['body']);
		$reply = $client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertSame($id, $reply->json()['recurrenceId']);
		$ownerRead = $scene->get($uid);
		$ownerInstance = self::selected($ownerRead['calendar'], $id);
		$address = 'mailto:' . $guest . '@example.invalid';
		$answers = array_values(array_filter($ownerInstance->select('ATTENDEE'), static fn ($property): bool => (string)$property === $address));
		self::assertCount(1, $answers);
		self::assertSame('ACCEPTED', (string)$answers[0]['PARTSTAT']);
		self::assertSame('NEEDS-ACTION', (string)RecurringCalendarScene::master($ownerRead['calendar'])->ATTENDEE['PARTSTAT']);
		self::assertSame('mailto:' . $scene->owner . '@example.invalid', $reply->json()['scheduling']['participants'][0]['email']);
	}

	/** @param bool $allDay DATE or timed imported pattern. @return string Master and unrelated external override, LF-separated. */
	private static function series(bool $allDay): string {
		$start = $allDay ? 'DTSTART;VALUE=DATE:20260316' : 'DTSTART;TZID=Europe/Berlin:20260316T090000';
		$end = $allDay ? 'DTEND;VALUE=DATE:20260317' : 'DTEND;TZID=Europe/Berlin:20260316T100000';
		$excluded = $allDay ? 'EXDATE;VALUE=DATE:20260406' : 'EXDATE;TZID=Europe/Berlin:20260406T090000';
		$rid = $allDay ? 'RECURRENCE-ID;VALUE=DATE:20260323' : 'RECURRENCE-ID;TZID=Europe/Berlin:20260323T090000';
		$moved = $allDay ? "DTSTART;VALUE=DATE:20260324\nDTEND;VALUE=DATE:20260325" : "DTSTART:20260324T110000Z\nDTEND:20260324T120000Z";
		return "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260301T000000Z\nSEQUENCE:7\n$start\n$end\nRRULE:FREQ=WEEKLY;COUNT=4\n$excluded\nSUMMARY:Master\n"
			. "X-CLIENT:master\nBEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT15M\nDESCRIPTION:Original\nEND:VALARM\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260302T000000Z\nSEQUENCE:11\n$rid\n$moved\nSUMMARY:External\nX-CLIENT:external\nEND:VEVENT";
	}

	/** @param string $ics Raw native GET bytes. @param string|null $marker Unique external marker, or null for the master. @return string Original CRLF component bytes. */
	private static function block(string $ics, ?string $marker): string {
		preg_match_all('/BEGIN:VEVENT\r\n.*?END:VEVENT\r\n/s', $ics, $matches);
		$blocks = array_values(array_filter($matches[0], static fn (string $block): bool => $marker === null ? !str_contains($block, "\r\nRECURRENCE-ID") : str_contains($block, $marker)));
		self::assertCount(1, $blocks);
		return $blocks[0];
	}

	/** @param VCalendar $calendar Native readback. @param string $id Original DATE or UTC instant. @return VEvent Exactly one stored override, independent of the moved DTSTART. */
	private static function selected(VCalendar $calendar, string $id): VEvent {
		$matches = [];
		foreach ($calendar->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if ($rid === null) { continue; }
			$date = $rid->getDateTime(new DateTimeZone('UTC'));
			$value = $rid->hasTime() ? $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : $date->format('Y-m-d');
			if ($value === $id) { $matches[] = $event; }
		}
		self::assertCount(1, $matches);
		return $matches[0];
	}
}
