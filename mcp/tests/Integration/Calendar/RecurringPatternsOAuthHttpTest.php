<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;

/** Real endpoint-issued OAuth writes, independently expanded and read back by native CalDAV. */
#[Group('calendar')]
final class RecurringPatternsOAuthHttpTest extends OAuthAccountTestCase {
	/** @param array<string,mixed> $dates Published recurrence input. @param list<string> $expected Hand-checked native starts. @param string $start Inclusive window. @param string $end Exclusive window. @return void Base grant loss and pure previews precede one create and one duration update. */
	#[DataProviderExternal(RecurringCalendarPatterns::class, 'patterns')]
	public function testOAuthCreatesAndEditsEachNativeRecurrencePattern(array $dates, array $expected, string $start, string $end): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene, OAuthWriteLifecycle $flow) use ($dates, $expected, $start, $end): void {
			$snapshot = fn (): array => $scene->objects($scene->calendar);
			$args = ['calendar' => $scene->calendar, 'summary' => 'Q3 recurring OAuth', 'alarms' => [['minutesBefore' => 15]]] + $dates;
			$plan = $scene->client->tool('calendar_create_event', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertSame($expected, $plan->structured()['recurrence']['first']);
			self::assertFalse($plan->structured()['recurrence']['more']);
			self::assertSame([], $snapshot());
			$made = $flow->confirm('calendar_create_event', $args, 'calendar', 'create', $snapshot)->json();
			$uid = $made['uid'];
			$before = $scene->get($uid);
			RecurringCalendarScene::assertReceipt($made, $before);
			self::assertSame('applied', $made['alarmReceipt']['status']);
			self::assertCount(1, $snapshot(), 'One DAV resource owns every occurrence');
			self::assertSame($expected, $scene->expanded($uid, $start, $end));
			$master = RecurringCalendarScene::master($before['calendar']);
			$allDay = (bool)($dates['allDay'] ?? false);
			self::assertSame($allDay, !$master->DTSTART->hasTime());
			if (isset($dates['timeZone']) && $dates['timeZone'] !== 'UTC') { self::assertSame($dates['timeZone'], (string)$master->DTSTART['TZID']); }
			$newEnd = (new DateTimeImmutable($dates['end']))->modify($allDay ? '+1 day' : '+30 minutes')->format($allDay ? 'Y-m-d' : DATE_ATOM);
			$updated = $flow->confirm('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $made['etag'], 'end' => $newEnd],
				'calendar', 'edit', $snapshot)->json();
			$after = $scene->get($uid);
			RecurringCalendarScene::assertReceipt($updated, $after);
			self::assertSame($made['recurrence'], $updated['recurrence']);
			self::assertSame($expected, $scene->expanded($uid, $start, $end));
			$newMaster = RecurringCalendarScene::master($after['calendar']);
			self::assertSame($master->VALARM->serialize(), $newMaster->VALARM->serialize());
			self::assertSame((int)(string)$master->SEQUENCE + 1, (int)(string)$newMaster->SEQUENCE);
			self::assertSame($newEnd, $newMaster->DTEND->getDateTime()->format($allDay ? 'Y-m-d' : DATE_ATOM));
		});
	}

	/** @return void An endless preview is honestly bounded and creates no DAV object. */
	public function testOAuthEndlessPreviewShowsOnlyABoundedSample(): void {
		(new OAuthRecurringFixture($this->user, self::VERIFIER, self::CHALLENGE))->run(function (RecurringCalendarScene $scene): void {
			$plan = $scene->client->tool('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Q3 endless plan',
				'start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true, 'recurrence' => ['frequency' => 'DAILY']]);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertCount(10, $plan->structured()['recurrence']['first']);
			self::assertTrue($plan->structured()['recurrence']['more']);
			self::assertFalse($plan->structured()['recurrence']['ends']);
			self::assertContains('recurrence_samples', array_column($plan->structured()['warnings'], 'type'));
			self::assertSame([], $scene->objects($scene->calendar));
		});
	}
}
