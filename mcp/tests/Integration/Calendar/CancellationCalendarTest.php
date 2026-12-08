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
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use Sabre\VObject\Reader;

/** Public cancellation through native PUT/plugins and independent owner/guest DAV readback; never DELETE of the series. */
#[Group('calendar')]
final class CancellationCalendarTest extends IntegrationTestCase {
	/** Owns every disposable account and collection, even when setup fails. */
	private ?RecurringCalendarScene $scene = null;

	/** @return void Independent actors receive the three cancellation grants explicitly, never through an upgraded Full. */
	protected function setUp(): void {
		parent::setUp(); $this->scene = new RecurringCalendarScene(); $this->scene->open();
		foreach (['delete', 'occurrence.delete', 'occurrence.edit'] as $operation) {
			Server::get(GrantPolicy::class)->setGrant($this->scene->owner, 'calendar', $operation, true);
		}
	}

	/** @return void Only this scene's actors and configuration are removed/restored. */
	protected function tearDown(): void {
		try { $this->scene?->close(); } finally { parent::tearDown(); }
	}

	/** @return iterable<string, array{bool}> Native DATE and timed TZID/DST representations. */
	public static function types(): iterable { yield 'DATE' => [true]; yield 'TZID and DST' => [false]; }

	/** @param bool $allDay Native value type. @return void One instance disappears while UID/resource, external override and remaining REPORT instances survive. */
	#[DataProvider('types')]
	public function testCancellationPreservesTheSeriesAndOtherImportedOverride(bool $allDay): void {
		$scene = $this->scene; $before = $scene->seed('cancel-one', self::series($allDay));
		$id = $allDay ? '2026-03-30' : '2026-03-30T07:00:00Z';
		$args = ['calendar' => $scene->calendar, 'uid' => 'cancel-one', 'recurrenceId' => $id, 'etag' => $before['etag']];
		$plan = $scene->client->tool('calendar_cancel_occurrence', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame('occurrence', $plan->structured()['cancellation']['scope']);
		self::assertSame($before['body'], $scene->get('cancel-one')['body']);
		$result = $scene->client->write('calendar_cancel_occurrence', $args);
		self::assertTrue($result->ok(), $result->describe());
		$after = $scene->get('cancel-one'); $item = $result->json();
		self::assertSame('cancel-one', $item['uid']);
		self::assertSame('applied', $item['cancellationReceipt']['status']);
		self::assertTrue($item['cancelled']);
		self::assertTrue($item['cancellationReceipt']['objectPreserved']);
		self::assertTrue($item['cancellationReceipt']['otherComponentsUnchanged']);
		self::assertSame(trim($after['etag'], '"'), trim($item['etag'], '"'));
		self::assertSame('master-import', (string)RecurringCalendarScene::master($after['calendar'])->{'X-KEEP'});
		self::assertSame(array_values($before['calendar']->select('VEVENT'))[1]->serialize(), array_values($after['calendar']->select('VEVENT'))[1]->serialize());
		$expected = $allDay ? ['2026-03-16', '2026-03-24', '2026-04-06']
			: ['2026-03-16T08:00:00+00:00', '2026-03-24T08:00:00+00:00', '2026-04-06T07:00:00+00:00'];
		self::assertSame($expected, $scene->expanded('cancel-one', '20260301T000000Z', '20260408T000000Z'));
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_cancel_occurrence', $args), 'etag', true);
		$again = $scene->client->write('calendar_cancel_occurrence', array_diff_key($args, ['etag' => true]));
		self::assertTrue($again->ok(), $again->describe());
		self::assertTrue($again->json()['alreadyCancelled']);
		self::assertSame($after['etag'], $scene->get('cancel-one')['etag']);
		self::assertSame($after['body'], $scene->get('cancel-one')['body']);
	}

	/** @return void Last finite instance is refused before plan/PUT, with the existing whole-series deletion named as the alternative. */
	public function testLastFiniteOccurrenceIsRefusedWithoutDeletingTheObject(): void {
		$scene = $this->scene;
		$before = $scene->seed('last', "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\nDTSTART;VALUE=DATE:20260316\nDTEND;VALUE=DATE:20260317\nRRULE:FREQ=DAILY;COUNT=1\nEND:VEVENT");
		$args = ['calendar' => $scene->calendar, 'uid' => 'last', 'recurrenceId' => '2026-03-16'];
		$reason = 'This is the last remaining occurrence of the finite series. Use calendar_delete_event to delete the whole series instead.';
		RecurringCalendarScene::assertRefused($scene->client->tool('calendar_cancel_occurrence', $args), $reason);
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_cancel_occurrence', $args), $reason);
		self::assertSame($before['body'], $scene->get('last')['body']);
		self::assertSame($before['etag'], $scene->get('last')['etag']);
	}

	/** @return void Revocation wins after preview and before selector validation or a native effect. */
	public function testRevokedOccurrenceDeleteCannotWriteAfterPreview(): void {
		$scene = $this->scene; $before = $scene->seed('revoked-cancel', self::series(true));
		$args = ['calendar' => $scene->calendar, 'uid' => 'revoked-cancel', 'recurrenceId' => '2026-03-30'];
		self::assertTrue($scene->client->tool('calendar_cancel_occurrence', $args)->ok());
		Server::get(GrantPolicy::class)->setGrant($scene->owner, 'calendar', 'occurrence.delete', false);
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_cancel_occurrence', $args), 'calendar.occurrence.delete', true);
		self::assertSame($before['body'], $scene->get('revoked-cancel')['body']);
	}

	/** @return iterable<string, array{bool, bool}> Existing override controls CANCEL versus REQUEST; suppression prevents both. */
	public static function invitations(): iterable {
		foreach ([false, true] as $existing) {
			foreach ([false, true] as $notify) { yield ($existing ? 'existing' : 'new') . ($notify ? ' notify' : ' suppress') => [$existing, $notify]; }
		}
	}

	/** @param bool $existing Organizer already delivered an override. @param bool $notify Scheduling opt-in. @return void Native inbox messages and guest copies agree with the plan's method, never an invented delivery receipt. */
	#[DataProvider('invitations')]
	public function testNativeCancellationOrUpdateReachesOnlyTheSelectedGuestInstance(bool $existing, bool $notify): void {
		$scene = $this->scene; $guest = $scene->account();
		$start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+7 days')->setTime(9, 0);
		$created = $scene->client->write('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Native cancellation',
			'start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC',
			'recurrence' => ['frequency' => 'DAILY', 'count' => 3], 'attendees' => [$guest], 'send_invitations' => true]);
		self::assertTrue($created->ok(), $created->describe()); $uid = $created->json()['uid'];
		$id = $start->modify('+1 day')->format('Y-m-d\TH:i:s\Z');
		if ($existing) {
			$changed = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid,
				'recurrenceId' => $id, 'summary' => 'Already changed', 'send_invitations' => true]);
			self::assertTrue($changed->ok(), $changed->describe());
		}
		$dav = LoginFactory::basic($guest); $home = '/remote.php/dav/calendars/' . $guest . '/';
		$inbox = $scene->objects($home . 'inbox/', $dav); $copies = $scene->objects($home . 'personal/', $dav);
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'recurrenceId' => $id, 'send_invitations' => $notify];
		$before = $scene->get($uid); $plan = $scene->client->tool('calendar_cancel_occurrence', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		if ($notify) { self::assertStringContainsString($existing ? 'REQUEST' : 'CANCEL', $plan->structured()['scheduling']['message']); }
		self::assertSame($inbox, $scene->objects($home . 'inbox/', $dav));
		self::assertSame($before['body'], $scene->get($uid)['body']);
		$result = $scene->client->write('calendar_cancel_occurrence', $args);
		self::assertTrue($result->ok(), $result->describe());
		self::assertSame('applied', $result->json()['cancellationReceipt']['status']);
		$received = array_diff_key($scene->objects($home . 'inbox/', $dav), $inbox);
		$messages = array_map(static fn (string $ics) => Reader::read($ics), array_values($received));
		if (!$notify) {
			self::assertSame([], $messages); self::assertSame($copies, $scene->objects($home . 'personal/', $dav)); return;
		}
		$matching = array_values(array_filter($messages, static fn ($calendar): bool => (string)$calendar->METHOD === ($existing ? 'REQUEST' : 'CANCEL')));
		self::assertCount(1, $matching);
		$instances = array_values(array_filter($matching[0]->select('VEVENT'), static fn ($event): bool => isset($event->{'RECURRENCE-ID'})));
		self::assertCount(1, $instances);
		self::assertSame($uid, (string)$instances[0]->UID);
		self::assertSame($start->modify('+1 day')->format('Ymd\THis\Z'), $instances[0]->{'RECURRENCE-ID'}->getValue());
		$afterCopies = array_values(array_filter($scene->objects($home . 'personal/', $dav), static fn (string $ics): bool => (string)Reader::read($ics)->VEVENT->UID === $uid));
		self::assertCount(1, $afterCopies);
		$guestCalendar = Reader::read($afterCopies[0]);
		file_put_contents('/tmp/mcp-it-observations.txt', '[rc5-cancellation-copies] ' . json_encode([
			'existing' => $existing, 'uid' => $uid, 'recurrenceId' => $id, 'inbox' => $received,
			'ownerAfter' => $scene->get($uid)['body'], 'guestAfter' => $afterCopies[0],
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
		$cancelled = array_values(array_filter($guestCalendar->select('VEVENT'), static fn ($event): bool => isset($event->{'RECURRENCE-ID'}) && (string)$event->STATUS === 'CANCELLED'));
		self::assertCount($existing ? 1 : 0, $cancelled);
		$methods = array_map(static fn ($message): string => (string)$message->METHOD, $messages); sort($methods);
		self::assertSame($existing ? ['REQUEST'] : ['CANCEL', 'REQUEST'], $methods);
		if (!$existing) {
			// CANCEL is followed by a replacement master REQUEST. Its EXDATE must keep the selected
			// date absent from the guest's real REPORT expansion, not merely present in the inbox.
			$guestMaster = RecurringCalendarScene::master($guestCalendar);
			self::assertSame($start->modify('+1 day')->format('Ymd\THis\Z'), $guestMaster->EXDATE->getValue());
			self::assertSame([$start->format(DATE_ATOM), $start->modify('+2 days')->format(DATE_ATOM)],
				$scene->expanded($uid, $start->modify('-1 day')->format('Ymd\THis\Z'), $start->modify('+4 days')->format('Ymd\THis\Z'), $home . 'personal/', $dav));
		}
	}

	/** @param bool $allDay Imported DATE or TZID series with an unrelated moved override. @return string Complete VEVENT blocks without reconstructing them through the tool. */
	private static function series(bool $allDay): string {
		$parameters = $allDay ? ';VALUE=DATE' : ';TZID=Europe/Berlin';
		$start = $allDay ? '20260316' : '20260316T090000'; $end = $allDay ? '20260317' : '20260316T100000';
		$rid = $allDay ? '20260323' : '20260323T090000'; $moved = $allDay ? '20260324' : '20260324T090000'; $movedEnd = $allDay ? '20260325' : '20260324T100000';
		return "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\nSEQUENCE:2\nDTSTART$parameters:$start\nDTEND$parameters:$end\n"
			. "RRULE:FREQ=WEEKLY;COUNT=4\nSUMMARY:Imported series\nX-KEEP:master-import\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260102T000000Z\nSEQUENCE:4\nRECURRENCE-ID$parameters:$rid\n"
			. "DTSTART$parameters:$moved\nDTEND$parameters:$movedEnd\nSUMMARY:Unrelated override\nX-KEEP:other-import\nEND:VEVENT";
	}
}
