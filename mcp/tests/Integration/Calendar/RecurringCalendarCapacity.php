<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceCapacityCases;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\Server;
use PHPUnit\Framework\Assert;
use Sabre\VObject\Recur\MaxInstancesExceededException;

/** The real pin's read-only indexer and the public preflight must agree before any DAV write. */
final class RecurringCalendarCapacity extends Assert {
	/** Same English reason is required in both public phases. */
	private const LIMIT = 'Nextcloud cannot store this series within its native recurrence expansion limit. Reduce the finite series or add exclusions before confirming.';

	/** @param RecurringCalendarScene $scene Disposable actor and independently observed DAV collection. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return iterable<string, array{string, bool, bool}> Exact native boundary corpus, also characterized locally without SQL. */
	public static function boundaries(): iterable {
		require_once __DIR__ . '/../../Unit/Modules/Calendar/RecurrenceCapacityCases.php';
		yield from RecurrenceCapacityCases::boundaries();
	}

	/** @return iterable<string, array{int, bool, bool}> Boundary with and without the native email/opt-in route. */
	public static function switches(): iterable {
		foreach ([3499, 3500] as $count) {
			yield $count . ' with email and scheduling' => [$count, true, true];
			yield $count . ' with local scheduling only' => [$count, false, true];
			yield $count . ' with scheduling suppressed' => [$count, true, false];
		}
	}

	/** @param int $count Boundary count. @param bool $imip Native email switch already set by the caller. @param bool $notify Caller scheduling opt-in. @return void Refuses before any local delivery when native IMip would overflow, otherwise independently reads the owner and guest copies. */
	public function testInvitationCapacity(int $count, bool $imip, bool $notify): void {
		$scene = $this->scene;
		$guest = $scene->account();
		$dav = LoginFactory::basic($guest);
		$home = '/remote.php/dav/calendars/' . $guest . '/';
		$inbox = $scene->objects($home . 'inbox/', $dav);
		$personal = $scene->objects($home . 'personal/', $dav);
		$start = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+7 days')->setTime(9, 0);
		$args = ['calendar' => $scene->calendar, 'summary' => 'Native invitation capacity', 'start' => $start->format(DATE_ATOM),
			'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC', 'attendees' => [$guest],
			'send_invitations' => $notify, 'recurrence' => ['frequency' => 'DAILY', 'count' => $count]];
		$major = (string)getenv('MCP_IT_NC');
		self::assertContains($major, ['34', '35']);
		$refused = $count === 3500 && ($major === '34' || ($imip && $notify));
		$plan = $scene->client->tool('calendar_create_event', $args);
		if ($refused) { RecurringCalendarScene::assertRefused($plan, self::LIMIT); }
		else { self::assertTrue($plan->ok(), $plan->describe()); }
		self::assertSame([], $scene->objects($scene->calendar));
		self::assertSame($inbox, $scene->objects($home . 'inbox/', $dav));
		self::assertSame($personal, $scene->objects($home . 'personal/', $dav));
		$result = $scene->client->write('calendar_create_event', $args);
		if ($refused) {
			RecurringCalendarScene::assertRefused($result, self::LIMIT);
			self::assertSame([], $scene->objects($scene->calendar));
			self::assertSame($inbox, $scene->objects($home . 'inbox/', $dav));
			self::assertSame($personal, $scene->objects($home . 'personal/', $dav));
			return;
		}
		self::assertTrue($result->ok(), $result->describe());
		$uid = $result->json()['uid'];
		$read = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($result->json(), $read);
		self::assertSame('FREQ=DAILY;COUNT=' . $count, (string)RecurringCalendarScene::master($read['calendar'])->RRULE);
		$nextInbox = array_diff_key($scene->objects($home . 'inbox/', $dav), $inbox);
		if (!$notify) {
			self::assertSame([], $nextInbox);
			self::assertSame($personal, $scene->objects($home . 'personal/', $dav));
			return;
		}
		self::assertCount(1, $nextInbox);
		$request = \Sabre\VObject\Reader::read(array_values($nextInbox)[0]);
		self::assertSame('REQUEST', (string)$request->METHOD);
		self::assertSame($uid, (string)RecurringCalendarScene::master($request)->UID);
		self::assertSame('FREQ=DAILY;COUNT=' . $count, (string)RecurringCalendarScene::master($request)->RRULE);
		$copies = array_filter($scene->objects($home . 'personal/', $dav), static fn (string $bytes): bool => str_contains($bytes, 'UID:' . $uid));
		self::assertCount(1, $copies);
		self::assertSame('FREQ=DAILY;COUNT=' . $count, (string)RecurringCalendarScene::master(\Sabre\VObject\Reader::read(array_values($copies)[0]))->RRULE);
	}

	/** @param string $data External serialized object. @param bool $nc34 NC34 indexing acceptance. @param bool $nc35 NC35 indexing acceptance. @return void Pure indexing only, no backend mutation or query. */
	public function testNativeIndexBoundary(string $data, bool $nc34, bool $nc35): void {
		$major = (string)getenv('MCP_IT_NC');
		self::assertContains($major, ['34', '35']);
		$accepted = $major === '34' ? $nc34 : $nc35;
		try {
			$index = Server::get(CalDavBackend::class)->getDenormalizedData($data);
			self::assertTrue($accepted, 'Native indexer admitted the expected boundary overflow');
			self::assertSame('capacity', $index['uid']);
		} catch (MaxInstancesExceededException) { self::assertFalse($accepted); }
		self::assertSame([], $this->scene->objects($this->scene->calendar), 'Read-only indexing cannot create an object');
	}

	/** @return void COUNT3499 is written/read by native REPORT; COUNT3500 is refused before the plan only on the pin that cannot store it. */
	public function testFiniteSeriesCapacityIsAdmittedBeforeTheWrite(): void {
		$scene = $this->scene;
		$major = (string)getenv('MCP_IT_NC');
		self::assertContains($major, ['34', '35']);
		foreach ([3499, 3500] as $count) {
			$args = ['calendar' => $scene->calendar, 'summary' => 'Native COUNT capacity', 'start' => '2026-01-01', 'end' => '2026-01-02',
				'allDay' => true, 'recurrence' => ['frequency' => 'DAILY', 'count' => $count]];
			$before = $scene->objects($scene->calendar);
			$plan = $scene->client->tool('calendar_create_event', $args);
			if ($count === 3500 && $major === '34') {
				RecurringCalendarScene::assertRefused($plan, self::LIMIT);
				RecurringCalendarScene::assertRefused($scene->client->write('calendar_create_event', $args), self::LIMIT);
				self::assertSame($before, $scene->objects($scene->calendar));
				continue;
			}
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertCount(10, $plan->structured()['recurrence']['first']);
			self::assertTrue($plan->structured()['recurrence']['more']);
			self::assertSame($before, $scene->objects($scene->calendar));
			$created = $scene->client->write('calendar_create_event', $args);
			self::assertTrue($created->ok(), $created->describe());
			$uid = $created->json()['uid'];
			$stored = $scene->get($uid);
			RecurringCalendarScene::assertReceipt($created->json(), $stored);
			self::assertSame('FREQ=DAILY;COUNT=' . $count, (string)RecurringCalendarScene::master($stored['calendar'])->RRULE);
			$last = (new DateTimeImmutable('2026-01-01T00:00:00Z'))->modify('+' . ($count - 1) . ' days');
			if ($count === 3499) {
				self::assertSame([$last->format('Y-m-d')], $scene->expanded($uid, $last->format('Ymd\THis\Z'), $last->modify('+1 day')->format('Ymd\THis\Z')));
			}
			self::assertSame($stored['body'], $scene->get($uid)['body']);
		}
	}
}
