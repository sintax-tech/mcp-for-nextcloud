<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;

/** Recurrence admission, validation and native concurrency through the HTTP-consent OAuth client. */
#[Group('calendar')]
final class RecurringAdmissionOAuthHttpTest extends OAuthAccountTestCase {
	/** Exact English public reason, independent of the product translator. */
	private const GRANT = 'The recurrence argument needs the calendar.recurrence permission of this app, which is not granted to you.';

	/** @return void Losing recurrence refuses both phases and confirmed timing changes; published text editing remains available. */
	public function testOAuthRecurrenceRevocationCannotBeReplacedByBaseWriteGrants(): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene, OAuthWriteLifecycle $flow): void {
			$policy = Server::get(GrantPolicy::class);
			$snapshot = fn (): array => $scene->objects($scene->calendar);
			$args = ['calendar' => $scene->calendar, 'summary' => 'Q3 grant proof', 'start' => '2027-06-01', 'end' => '2027-06-02',
				'allDay' => true, 'recurrence' => ['frequency' => 'DAILY', 'count' => 3]];
			$policy->setGrant($this->uid, 'calendar', 'recurrence', false);
			foreach ([[], ['confirm' => true]] as $phase) {
				RecurringCalendarScene::assertRefused($scene->client->tool('calendar_create_event', ['recurrence' => ['count' => 0]] + $args + $phase), self::GRANT, true);
				self::assertSame([], $snapshot());
			}
			$policy->setGrant($this->uid, 'calendar', 'recurrence', true);
			self::assertTrue($scene->client->tool('calendar_create_event', $args)->ok());
			$policy->setGrant($this->uid, 'calendar', 'recurrence', false);
			RecurringCalendarScene::assertRefused($scene->client->tool('calendar_create_event', $args + ['confirm' => true]), self::GRANT, true);
			self::assertSame([], $snapshot());
			$policy->setGrant($this->uid, 'calendar', 'recurrence', true);
			$made = $flow->confirm('calendar_create_event', $args, 'calendar', 'create', $snapshot)->json();
			$before = $scene->get($made['uid']);
			$identity = ['calendar' => $scene->calendar, 'uid' => $made['uid']];
			$update = $identity + ['end' => '2027-06-03', 'etag' => $made['etag']];
			self::assertTrue($scene->client->tool('calendar_update_event', $update)->ok());
			$policy->setGrant($this->uid, 'calendar', 'recurrence', false);
			RecurringCalendarScene::assertRefused($scene->client->tool('calendar_update_event', $update + ['confirm' => true]),
				'Conflict: changing dates of a recurring series is not supported.', true);
			self::assertSame($before['body'], $scene->get($made['uid'])['body']);
			self::assertSame($before['etag'], $scene->get($made['uid'])['etag']);
			$text = $flow->confirm('calendar_update_event', $identity + ['summary' => 'Q3 text remains available', 'etag' => $made['etag']], 'calendar', 'edit', $snapshot)->json();
			$stored = $scene->get($made['uid']);
			self::assertSame('Q3 text remains available', (string)RecurringCalendarScene::master($stored['calendar'])->SUMMARY);
			foreach (['RRULE', 'EXDATE', 'RDATE', 'DTSTART', 'DTEND'] as $property) {
				$beforeValues = array_map(static fn ($value): string => $value->serialize(), RecurringCalendarScene::master($before['calendar'])->select($property));
				$afterValues = array_map(static fn ($value): string => $value->serialize(), RecurringCalendarScene::master($stored['calendar'])->select($property));
				self::assertSame($beforeValues, $afterValues, 'A text-only edit preserves the native ' . $property . ', including absence');
			}
			$policy->setGrant($this->uid, 'calendar', 'recurrence', true);
			$done = $flow->confirm('calendar_update_event', $identity + ['end' => '2027-06-03', 'etag' => $text['etag']], 'calendar', 'edit', $snapshot)->json();
			RecurringCalendarScene::assertReceipt($done, $scene->get($made['uid']));
			self::assertSame($made['recurrence'], $done['recurrence']);
			self::assertSame('2027-06-03', RecurringCalendarScene::master($scene->get($made['uid'])['calendar'])->DTEND->getDateTime()->format('Y-m-d'));
		});
	}

	/** @param array<string,mixed> $recurrence Invalid native recurrence combination. @param string $reason Fixed public reason. @return void Neither create nor update can write in either phase. */
	#[DataProviderExternal(RecurringCalendarAdmission::class, 'invalidRules')]
	public function testOAuthInvalidRecurrencePreservesAllNativeObjects(array $recurrence, string $reason): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene) use ($recurrence, $reason): void {
			$scene->seed('invalid-source', self::event());
			$before = $scene->objects($scene->calendar);
			$create = ['calendar' => $scene->calendar, 'summary' => 'Q3 invalid series', 'start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true, 'recurrence' => $recurrence];
			$update = ['calendar' => $scene->calendar, 'uid' => 'invalid-source', 'etag' => $scene->get('invalid-source')['etag'], 'recurrence' => $recurrence];
			foreach (['calendar_create_event' => $create, 'calendar_update_event' => $update] as $tool => $arguments) {
				foreach ([[], ['confirm' => true]] as $phase) {
					RecurringCalendarScene::assertRefused($scene->client->tool($tool, $arguments + $phase), $reason);
					self::assertSame($before, $scene->objects($scene->calendar));
				}
			}
		});
	}

	/** @return void A native conditional PUT between OAuth preview and confirmation is never overwritten. */
	public function testOAuthOldEtagCannotReplaceTheNativeDavWinner(): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene): void {
			$before = $scene->seed('race', self::event());
			$args = ['calendar' => $scene->calendar, 'uid' => 'race', 'etag' => $before['etag'], 'recurrence' => ['frequency' => 'DAILY', 'count' => 4]];
			$plan = $scene->client->tool('calendar_update_event', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertSame(trim($before['etag'], '"'), trim($plan->structured()['etag'], '"'));
			$winnerBytes = str_replace('SUMMARY:Q3 external series', 'SUMMARY:Q3 native winner', $before['body']);
			$put = $scene->request('PUT', $scene->path('race'), $winnerBytes, ['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
			self::assertSame(204, $put['status']);
			$winner = $scene->get('race');
			self::assertNotSame($before['etag'], $winner['etag']);
			RecurringCalendarScene::assertRefused($scene->client->tool('calendar_update_event', $args + ['confirm' => true]), 'Conflict: the event was changed by another person (etag diverged).');
			self::assertSame($winner['body'], $scene->get('race')['body']);
			self::assertSame($winner['etag'], $scene->get('race')['etag']);
			$stale = $scene->request('PUT', $scene->path('race'), $before['body'], ['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
			self::assertSame(412, $stale['status']);
			self::assertSame($winner['body'], $scene->get('race')['body']);
		});
	}

	/** @return string External series that enters the native CalDAV plugin pipeline in seed(). */
	private static function event(): string {
		return "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20270601T000000Z\nSUMMARY:Q3 external series\nDTSTART;VALUE=DATE:20270601\nDTEND;VALUE=DATE:20270602\nRRULE:FREQ=DAILY;COUNT=3\nEND:VEVENT";
	}
}
