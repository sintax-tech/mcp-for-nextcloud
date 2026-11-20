<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use PHPUnit\Framework\Assert;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient};
use OCP\Server;

/** Real-request admission, revalidation and ETag failures leave independently observed DAV resources unchanged. */
final class RecurringCalendarAdmission extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return void Missing or revoked recurrence grant denies both public phases, while published text edits still work. */
	public function testGrantLossBetweenPlanAndEffectHasNoWrite(): void {
		$scene = $this->scene;
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', false);
		$args = ['calendar' => $scene->calendar, 'summary' => 'Grant proof', 'start' => '2027-06-01', 'end' => '2027-06-02',
			'allDay' => true, 'recurrence' => ['frequency' => 'DAILY', 'count' => 3]];
		foreach ([[], ['confirm' => true]] as $phase) {
			$denied = $scene->client->tool('calendar_create_event', ['recurrence' => ['count' => 0]] + $args + $phase);
			RecurringCalendarScene::assertRefused($denied,
				'The recurrence argument needs the calendar.recurrence permission of this app, which is not granted to you.', true);
			self::assertSame([], $scene->objects($scene->calendar));
		}
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', true);
		$policy->setGrant($scene->owner, 'calendar', 'create', false);
		foreach ([[], ['confirm' => true]] as $phase) {
			RecurringCalendarScene::assertRefused($scene->client->tool('calendar_create_event', $args + $phase), 'Unknown tool', true);
			self::assertSame([], $scene->objects($scene->calendar), 'Recurrence never substitutes for the base create grant');
		}
		$policy->setGrant($scene->owner, 'calendar', 'create', true);
		$plan = $scene->client->tool('calendar_create_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', false);
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_create_event', $args),
			'The recurrence argument needs the calendar.recurrence permission of this app, which is not granted to you.', true);
		self::assertSame([], $scene->objects($scene->calendar));
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', true);
		$created = $scene->client->write('calendar_create_event', $args);
		self::assertTrue($created->ok(), $created->describe());
		$uid = $created->json()['uid'];
		$before = $scene->get($uid);
		$update = ['calendar' => $scene->calendar, 'uid' => $uid, 'end' => '2027-06-03'];
		self::assertTrue($scene->client->tool('calendar_update_event', $update)->ok());
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', false);
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_update_event', $update),
			'Conflict: changing dates of a recurring series is not supported.', true);
		self::assertSame($before['body'], $scene->get($uid)['body']);
		self::assertSame($before['etag'], $scene->get($uid)['etag']);
		$text = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid, 'summary' => 'Allowed text edit']);
		self::assertTrue($text->ok(), $text->describe());
		self::assertSame('Allowed text edit', (string)RecurringCalendarScene::master($scene->get($uid)['calendar'])->SUMMARY);
		$policy->setGrant($scene->owner, 'calendar', 'recurrence', true);
		self::assertTrue($scene->client->tool('calendar_update_event', $update)->ok());
		$before = $scene->get($uid);
		$policy->setGrant($scene->owner, 'calendar', 'edit', false);
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_update_event', $update), 'Unknown tool', true);
		self::assertSame($before['body'], $scene->get($uid)['body'], 'Recurrence never substitutes for the base edit grant');
	}

	/** @return void A competing DAV edit invalidates the preview ETag; a stale native If-Match also returns 412. */
	public function testConcurrentExternalPutIsNeverOverwritten(): void {
		$scene = $this->scene;
		$before = $scene->seed('race', self::event());
		$args = ['calendar' => $scene->calendar, 'uid' => 'race', 'recurrence' => ['frequency' => 'DAILY', 'count' => 4]];
		$plan = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame(trim($before['etag'], '"'), trim($plan->structured()['etag'], '"'));
		$concurrent = str_replace('SUMMARY:Admission proof', 'SUMMARY:External competing edit', $before['body']);
		$put = $scene->request('PUT', $scene->path('race'), $concurrent,
			['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
		self::assertSame(204, $put['status']);
		$winner = $scene->get('race');
		self::assertNotSame($before['etag'], $winner['etag']);
		$refused = $scene->client->write('calendar_update_event', $args + ['etag' => $plan->structured()['etag']]);
		RecurringCalendarScene::assertRefused($refused, 'Conflict: the event was changed by another person (etag diverged).');
		self::assertSame($winner['body'], $scene->get('race')['body']);
		self::assertSame($winner['etag'], $scene->get('race')['etag']);
		$stale = $scene->request('PUT', $scene->path('race'), $before['body'],
			['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
		self::assertSame(412, $stale['status']);
		self::assertSame($winner['body'], $scene->get('race')['body']);
	}

	/** @return void Shared writes require acknowledgment; withdrawing the native share after preview blocks the effect. */
	public function testSharedAcknowledgmentAndNativeAclRevocation(): void {
		$scene = $this->scene;
		$guest = $scene->account();
		$client = new McpClient(LoginFactory::bearer($guest));
		$scene->seed('shared-series', self::event());
		$this->share($scene, $guest, true);
		$list = $client->tool('calendar_list_calendars');
		self::assertTrue($list->ok(), $list->describe());
		$shared = array_values(array_filter($list->json(), static fn (array $c): bool => $c['owner'] === $scene->owner && $c['writable']));
		self::assertCount(1, $shared);
		$args = ['calendar' => $shared[0]['path'], 'uid' => 'shared-series', 'recurrence' => ['frequency' => 'DAILY', 'count' => 4]];
		$plan = $client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertNotEmpty($plan->structured()['shared']);
		$before = $scene->get('shared-series');
		RecurringCalendarScene::assertRefused($client->write('calendar_update_event', $args),
			'The plan changes a shared calendar belonging to someone else. Execution also requires confirm_shared: true.');
		self::assertSame($before['body'], $scene->get('shared-series')['body']);
		$applied = $client->write('calendar_update_event', $args + ['confirm_shared' => true]);
		self::assertTrue($applied->ok(), $applied->describe());
		$before = $scene->get('shared-series');
		RecurringCalendarScene::assertReceipt($applied->json(), $before);
		$args['recurrence']['count'] = 5;
		self::assertTrue($client->tool('calendar_update_event', $args)->ok());
		$this->share($scene, $guest, false);
		RecurringCalendarScene::assertRefused($client->write('calendar_update_event', $args + ['confirm_shared' => true]), 'Calendar or event not found.');
		self::assertSame($before['body'], $scene->get('shared-series')['body']);
		self::assertSame($before['etag'], $scene->get('shared-series')['etag']);
		$native = $scene->request('PUT', $scene->path('shared-series'), $before['body'],
			['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false'], LoginFactory::basic($guest));
		self::assertContains($native['status'], [403, 404], 'The native ACL itself also refuses the former sharee');
		self::assertSame($before['body'], $scene->get('shared-series')['body']);
	}

	/** @return iterable<string, array{array<string, mixed>, string}> Native-invalid combinations and fixed English reasons. */
	public static function invalidRules(): iterable {
		yield 'RRULE and RDATE' => [['frequency' => 'DAILY', 'dates' => ['2027-06-02']],
			'Give either a frequency or dates for the series, not both: Nextcloud ignores the rule when a series also has extra dates.'];
		yield 'COUNT and UNTIL' => [['frequency' => 'DAILY', 'count' => 2, 'until' => '2027-06-03']], 'Give count or until for the series, not both.'];
		yield 'DAILY ignores month days' => [['frequency' => 'DAILY', 'byMonthDay' => [1]],
			'Nextcloud ignores byMonthDay with the DAILY frequency, so the series would not match the rule; leave byMonthDay out or choose another frequency.'];
		yield 'excluded date is not an occurrence' => [['frequency' => 'WEEKLY', 'count' => 3, 'exceptDates' => ['2027-06-02']],
			'Each excluded date must be the start of an occurrence of the series.'];
		yield 'Tuesday start is off a Monday rule' => [['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3],
			'The start must itself be an occurrence of the rule: its weekday, day and month must be among those the rule lists.'];
		yield 'COUNT exceeds native ceiling' => [['frequency' => 'DAILY', 'count' => 3501],
			'recurrence.count: expected integer; minimum 1; maximum 3500'];
	}

	/**
	 * @param array<string, mixed> $recurrence Input that must be refused before creating a resource.
	 * @param string $reason Expected fixed English refusal from the public endpoint.
	 * @return void Both public phases refuse with no native resource or scheduling side effect.
	 */
	public function testInvalidRuleNeverWrites(array $recurrence, string $reason): void {
		$scene = $this->scene;
		$args = ['calendar' => $scene->calendar, 'summary' => 'Invalid recurrence', 'start' => '2027-06-01',
			'end' => '2027-06-02', 'allDay' => true, 'recurrence' => $recurrence];
		foreach ([[], ['confirm' => true]] as $phase) {
			RecurringCalendarScene::assertRefused($scene->client->tool('calendar_create_event', $args + $phase), $reason);
			self::assertSame([], $scene->objects($scene->calendar));
		}
	}

	/** @return string Neutral external series used by the concurrency and ACL proofs. */
	private static function event(): string {
		return "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20270601T000000Z\nSUMMARY:Admission proof\n"
			. "DTSTART;VALUE=DATE:20270601\nDTEND;VALUE=DATE:20270602\nRRULE:FREQ=DAILY;COUNT=3\nEND:VEVENT";
	}

	/**
	 * @param RecurringCalendarScene $scene Owner's native collection.
	 * @param string $guest Disposable sharee.
	 * @param bool $grant Whether to add or withdraw its write access.
	 * @return void Uses the same DAV sharing protocol as the existing CalendarScopeTest.
	 */
	private function share(RecurringCalendarScene $scene, string $guest, bool $grant): void {
		$href = '<d:href>principal:principals/users/' . $guest . '</d:href>';
		$reply = $scene->request('POST', $scene->calendar, '<o:share xmlns:d="DAV:" xmlns:o="http://owncloud.org/ns">'
			. ($grant ? "<o:set>$href<o:read-write/></o:set>" : "<o:remove>$href</o:remove>") . '</o:share>', ['Content-Type: application/xml']);
		self::assertContains($reply['status'], [200, 204]);
	}
}
