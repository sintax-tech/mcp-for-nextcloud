<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use Sabre\VObject\Reader;
use Throwable;

/** OAuth recurrence capacity is proved by real DAV writes, owner bytes and local scheduling, never a backend mutation. */
#[Group('calendar')]
final class RecurringCapacityOAuthHttpTest extends OAuthAccountTestCase {
	/** Exact public reason independent of the product's capacity preflight. */
	private const LIMIT = 'Nextcloud cannot store this series within its native recurrence expansion limit. Reduce the finite series or add exclusions before confirming.';

	/** @return void COUNT3499 is stored and expanded; COUNT3500 is admitted only on NC35, for both create and update. */
	public function testOAuthFiniteCapacityMatchesTheRunningPinOnCreateAndUpdate(): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene, OAuthWriteLifecycle $flow): void {
			$major = (string)getenv('MCP_IT_NC');
			self::assertContains($major, ['34', '35']);
			$snapshot = fn (): array => $scene->objects($scene->calendar);
			$args = ['calendar' => $scene->calendar, 'summary' => 'Q3 finite capacity', 'start' => '2026-01-01', 'end' => '2026-01-02',
				'allDay' => true, 'recurrence' => ['frequency' => 'DAILY', 'count' => 3499]];
			$plan = $scene->client->tool('calendar_create_event', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertCount(10, $plan->structured()['recurrence']['first']);
			self::assertTrue($plan->structured()['recurrence']['more']);
			self::assertSame([], $snapshot());
			$made = $flow->confirm('calendar_create_event', $args, 'calendar', 'create', $snapshot)->json();
			$uid = $made['uid'];
			$read = $scene->get($uid);
			RecurringCalendarScene::assertReceipt($made, $read);
			self::assertSame('FREQ=DAILY;COUNT=3499', (string)RecurringCalendarScene::master($read['calendar'])->RRULE);
			$last = (new DateTimeImmutable('2026-01-01T00:00:00Z'))->modify('+3498 days');
			self::assertSame([$last->format('Y-m-d')], $scene->expanded($uid, $last->format('Ymd\THis\Z'), $last->modify('+1 day')->format('Ymd\THis\Z')));
			$create = array_replace($args, ['recurrence' => ['frequency' => 'DAILY', 'count' => 3500]]);
			$update = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $made['etag'], 'recurrence' => $create['recurrence']];
			if ($major === '34') {
				$before = $snapshot();
				foreach (['calendar_create_event' => $create, 'calendar_update_event' => $update] as $tool => $arguments) {
					foreach ([[], ['confirm' => true]] as $phase) {
						OAuthRefusal::toolText($scene->client->tool($tool, $arguments + $phase), self::LIMIT);
						self::assertSame($before, $snapshot());
					}
				}
				$edited = $flow->confirm('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $made['etag'],
					'end' => '2026-01-03', 'recurrence' => $args['recurrence']], 'calendar', 'edit', $snapshot)->json();
				RecurringCalendarScene::assertReceipt($edited, $scene->get($uid));
				self::assertSame('FREQ=DAILY;COUNT=3499', (string)RecurringCalendarScene::master($scene->get($uid)['calendar'])->RRULE);
				self::assertCount(1, $snapshot());
				return;
			}
			$edited = $flow->confirm('calendar_update_event', $update, 'calendar', 'edit', $snapshot)->json();
			RecurringCalendarScene::assertReceipt($edited, $scene->get($uid));
			self::assertSame('FREQ=DAILY;COUNT=3500', (string)RecurringCalendarScene::master($scene->get($uid)['calendar'])->RRULE);
			$second = $flow->confirm('calendar_create_event', $create, 'calendar', 'create', $snapshot)->json();
			self::assertNotSame($uid, $second['uid']);
			RecurringCalendarScene::assertReceipt($second, $scene->get($second['uid']));
			self::assertSame('FREQ=DAILY;COUNT=3500', (string)RecurringCalendarScene::master($scene->get($second['uid'])['calendar'])->RRULE);
			self::assertCount(2, $snapshot());
		});
	}

	/** @param int $count Finite native boundary. @param bool $imip Native email switch. @param bool $notify Explicit scheduling opt-in. @return void Refusal has no owner/recipient effect; admitted writes deliver exactly the native local copies promised. */
	#[DataProviderExternal(RecurringCalendarCapacity::class, 'switches')]
	public function testOAuthCapacitySeparatesNativeIndexingFromInvitationLimits(int $count, bool $imip, bool $notify): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene, OAuthWriteLifecycle $flow) use ($count, $imip, $notify): void {
			$setting = new RecurringCalendarScheduling($scene);
			$failure = null;
			try {
				$setting->invitationSetting($imip);
				$guest = $scene->account();
				$dav = LoginFactory::basic($guest);
				$home = '/remote.php/dav/calendars/' . $guest . '/';
				$snapshot = fn (): array => ['owner' => $scene->objects($scene->calendar), 'inbox' => $scene->objects($home . 'inbox/', $dav), 'personal' => $scene->objects($home . 'personal/', $dav)];
				$before = $snapshot();
				$start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+7 days')->setTime(9, 0);
				$args = ['calendar' => $scene->calendar, 'summary' => 'Q3 invitation capacity', 'start' => $start->format(DATE_ATOM),
					'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC', 'attendees' => [$guest], 'send_invitations' => $notify,
					'recurrence' => ['frequency' => 'DAILY', 'count' => $count]];
				$major = (string)getenv('MCP_IT_NC');
				self::assertContains($major, ['34', '35']);
				if ($count === 3500 && ($major === '34' || ($imip && $notify))) {
					foreach ([[], ['confirm' => true]] as $phase) {
						OAuthRefusal::toolText($scene->client->tool('calendar_create_event', $args + $phase), self::LIMIT);
						self::assertSame($before, $snapshot());
					}
					return;
				}
				$made = $flow->confirm('calendar_create_event', $args, 'calendar', 'create', $snapshot)->json();
				$read = $scene->get($made['uid']);
				RecurringCalendarScene::assertReceipt($made, $read);
				$master = RecurringCalendarScene::master($read['calendar']);
				self::assertSame('FREQ=DAILY;COUNT=' . $count, (string)$master->RRULE);
				self::assertSame($notify, $made['scheduling']['requested']);
				self::assertSame($imip, $made['scheduling']['imipEnabled']);
				self::assertCount(1, $made['scheduling']['participants']);
				self::assertSame((string)$master->ATTENDEE, $made['scheduling']['participants'][0]['email']);
				self::assertSame($notify ? (string)$master->ATTENDEE['SCHEDULE-STATUS'] : null, $made['scheduling']['participants'][0]['scheduleStatus']);
				$after = $snapshot();
				self::assertCount(1, $after['owner']);
				self::assertSame($before['inbox'], array_intersect_key($after['inbox'], $before['inbox']));
				self::assertSame($before['personal'], array_intersect_key($after['personal'], $before['personal']));
				if (!$notify) {
					self::assertSame($before['inbox'], $after['inbox']);
					self::assertSame($before['personal'], $after['personal']);
					return;
				}
				$requests = array_values(array_diff_key($after['inbox'], $before['inbox']));
				$copies = array_values(array_diff_key($after['personal'], $before['personal']));
				self::assertCount(1, $requests);
				self::assertCount(1, $copies);
				self::assertSame('REQUEST', (string)Reader::read($requests[0])->METHOD);
				foreach ([$requests[0], $copies[0]] as $bytes) {
					$event = RecurringCalendarScene::master(Reader::read($bytes));
					foreach (['UID', 'DTSTART', 'DTEND', 'RRULE', 'SUMMARY', 'SEQUENCE', 'ORGANIZER'] as $field) { self::assertSame($master->$field->serialize(), $event->$field->serialize()); }
					self::assertSame((string)$master->ATTENDEE, (string)$event->ATTENDEE);
					self::assertSame('NEEDS-ACTION', (string)$event->ATTENDEE['PARTSTAT']);
				}
			} catch (Throwable $error) { $failure = $error; throw $error; }
			finally {
				try { $setting->restore(); }
				catch (Throwable $cleanup) {
					if ($failure === null) { throw $cleanup; }
					@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 recurrence scheduling cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
				}
			}
		});
	}
}
