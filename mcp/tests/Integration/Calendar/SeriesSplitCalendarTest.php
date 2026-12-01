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

/** Public split with the production exclusion gate: no HTTP binding override, skip or hand-sent forecast. */
#[Group('calendar')]
final class SeriesSplitCalendarTest extends IntegrationTestCase {
	/** Owns the accounts, collection and global switch restoration, including failed setups. */
	private ?RecurringCalendarScene $scene = null;

	/** @return void Explicit split grant, independent of the saved access level. */
	protected function setUp(): void {
		parent::setUp(); $this->scene = new RecurringCalendarScene(); $this->scene->open();
		Server::get(GrantPolicy::class)->setGrant($this->scene->owner, 'calendar', 'series.split', true);
	}

	/** @return void Only this scene's disposable resources are removed. */
	protected function tearDown(): void { try { $this->scene?->close(); } finally { parent::tearDown(); } }

	/** @return iterable<string, array{bool}> Native DATE and UTC representations. */
	public static function types(): iterable { yield 'DATE' => [true]; yield 'UTC' => [false]; }

	/** @param bool $allDay Native series type. @return void Both independently read objects and REPORT sets agree with the measured receipt and form a disjoint original set. */
	#[DataProvider('types')]
	public function testTwoNativeWritesKeepTheOriginalSetWithoutReservingThePreviewUid(bool $allDay): void {
		$scene = $this->scene; $start = self::start(); $cut = $start->modify('+2 days');
		$format = $allDay ? 'Y-m-d' : 'Y-m-d\TH:i:s\Z';
		$before = $scene->seed('split-native', self::series($start, $allDay));
		$from = $start->modify('-1 day')->format('Ymd\THis\Z'); $to = $start->modify('+6 days')->format('Ymd\THis\Z');
		$originalSet = $scene->expanded('split-native', $from, $to);
		$args = ['calendar' => $scene->calendar, 'uid' => 'split-native', 'splitFrom' => $cut->format($format), 'etag' => $before['etag']];
		$plan = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertFalse($plan->structured()['split']['newSeries']['uidReserved']);
		$previewUid = $plan->structured()['split']['newSeries']['uid'];
		self::assertSame(404, $scene->request('GET', $scene->path($previewUid))['status']);
		self::assertCount(1, $scene->objects($scene->calendar));
		self::assertSame($before['body'], $scene->get('split-native')['body']);
		$result = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($result->ok(), $result->describe()); $item = $result->json();
		self::assertSame('applied', $item['splitReceipt']['status']);
		self::assertFalse($item['splitReceipt']['automaticRetry']);
		$newUid = $item['splitReceipt']['newSeries']['uid']; self::assertNotSame($previewUid, $newUid);
		$old = $scene->get('split-native'); $new = $scene->get($newUid);
		foreach (['oldSeries' => $old, 'newSeries' => $new] as $stage => $read) {
			self::assertSame('accepted', $item['splitReceipt'][$stage]['write']);
			self::assertSame('verified', $item['splitReceipt'][$stage]['readback']);
			self::assertSame(trim($read['etag'], '"'), trim($item['splitReceipt'][$stage]['etag'], '"'));
			self::assertSame('external property', (string)RecurringCalendarScene::master($read['calendar'])->{'X-SPLIT-KEEP'});
		}
		$oldSet = $scene->expanded('split-native', $from, $to); $newSet = $scene->expanded($newUid, $from, $to);
		$expected = array_map(static fn (int $i): string => $start->modify('+' . $i . ' days')->format($allDay ? 'Y-m-d' : DATE_ATOM), range(0, 3));
		self::assertSame(array_slice($expected, 0, 2), $oldSet); self::assertSame(array_slice($expected, 2), $newSet);
		self::assertSame([], array_values(array_intersect($oldSet, $newSet))); self::assertSame($expected, $originalSet); self::assertSame($originalSet, [...$oldSet, ...$newSet]);
		$listed = $scene->client->tool('calendar_list_events', ['calendar' => $scene->calendar,
			'from' => $start->format('Y-m-d'), 'to' => $start->modify('+6 days')->format('Y-m-d')]);
		self::assertTrue($listed->ok(), $listed->describe()); self::assertCount(4, $listed->json());
		file_put_contents('/tmp/mcp-it-observations.txt', '[rc6b-split-objects] ' . json_encode([
			'allDay' => $allDay, 'receipt' => $item, 'old' => $old['body'], 'new' => $new['body'], 'originalSet' => $originalSet, 'oldSet' => $oldSet, 'newSet' => $newSet,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
	}

	/** @return void Revoking split after preview prevents either native write, even with a malformed selector. */
	public function testRevocationAfterPreviewLeavesOnlyTheOriginalObject(): void {
		$scene = $this->scene; $start = self::start(); $before = $scene->seed('split-revoked', self::series($start, false));
		$args = ['calendar' => $scene->calendar, 'uid' => 'split-revoked', 'splitFrom' => $start->modify('+2 days')->format(DATE_ATOM)];
		self::assertTrue($scene->client->tool('calendar_update_event', $args)->ok());
		Server::get(GrantPolicy::class)->setGrant($scene->owner, 'calendar', 'series.split', false);
		$args['splitFrom'] = 'invalid';
		RecurringCalendarScene::assertRefused($scene->client->write('calendar_update_event', $args), 'calendar.series.split', true);
		self::assertSame($before['body'], $scene->get('split-revoked')['body']); self::assertCount(1, $scene->objects($scene->calendar));
	}

	/** @return iterable<string, array{bool}> Forecasts are potential messages with either scheduling opt-in. */
	public static function invitations(): iterable { yield 'suppressed' => [false]; yield 'native scheduling' => [true]; }

	/** @param bool $notify Passed to both PUTs. @return void Independent inbox and copies prove actual native scheduling separately from both confirmed forecasts. */
	#[DataProvider('invitations')]
	public function testBothNativeSchedulingStagesOrTheirSuppression(bool $notify): void {
		$scene = $this->scene; $guest = $scene->account(); $start = self::start();
		$created = $scene->client->write('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Native split',
			'start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC',
			'recurrence' => ['frequency' => 'DAILY', 'count' => 4], 'attendees' => [$guest], 'send_invitations' => true]);
		self::assertTrue($created->ok(), $created->describe()); $uid = $created->json()['uid'];
		$dav = LoginFactory::basic($guest); $home = '/remote.php/dav/calendars/' . $guest . '/';
		$inbox = $scene->objects($home . 'inbox/', $dav); $copies = $scene->objects($home . 'personal/', $dav);
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'splitFrom' => $start->modify('+2 days')->format(DATE_ATOM), 'send_invitations' => $notify];
		$plan = $scene->client->tool('calendar_update_event', $args); self::assertTrue($plan->ok(), $plan->describe());
		self::assertNotEmpty($plan->structured()['split']['invitations']['newSeries']);
		self::assertNotEmpty($plan->structured()['split']['invitations']['oldSeries']);
		self::assertSame($inbox, $scene->objects($home . 'inbox/', $dav));
		$result = $scene->client->write('calendar_update_event', $args); self::assertTrue($result->ok(), $result->describe());
		$item = $result->json(); self::assertFalse($item['split']['invitations']['deliveryVerified']);
		$newUid = $item['splitReceipt']['newSeries']['uid'];
		$received = array_diff_key($scene->objects($home . 'inbox/', $dav), $inbox);
		if (!$notify) {
			self::assertSame([], $received); self::assertSame($copies, $scene->objects($home . 'personal/', $dav)); return;
		}
		$messages = array_map(static fn (string $ics) => Reader::read($ics), array_values($received));
		foreach (['newSeries' => $newUid, 'oldSeries' => $uid] as $stage => $id) {
			$matching = array_values(array_filter($messages, static fn ($m): bool => (string)$m->VEVENT->UID === $id));
			self::assertNotEmpty($matching, $stage . ' has native inbox evidence');
			$potential = array_column($item['split']['invitations'][$stage], 'method');
			foreach ($matching as $message) { self::assertContains((string)$message->METHOD, $potential); }
		}
		$from = $start->modify('-1 day')->format('Ymd\THis\Z'); $to = $start->modify('+6 days')->format('Ymd\THis\Z');
		self::assertSame([$start->format(DATE_ATOM), $start->modify('+1 day')->format(DATE_ATOM)], $scene->expanded($uid, $from, $to, $home . 'personal/', $dav));
		self::assertSame([$start->modify('+2 days')->format(DATE_ATOM), $start->modify('+3 days')->format(DATE_ATOM)], $scene->expanded($newUid, $from, $to, $home . 'personal/', $dav));
		file_put_contents('/tmp/mcp-it-observations.txt', '[rc6b-scheduling] ' . json_encode([
			'confirmed' => $item, 'inbox' => $received, 'guestCopies' => $scene->objects($home . 'personal/', $dav),
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
	}

	/** @return DateTimeImmutable Future UTC baseline, independent of the calendar year of CI. */
	private static function start(): DateTimeImmutable { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+14 days')->setTime(9, 0); }

	/** @param DateTimeImmutable $start Future seed anchor. @param bool $allDay Native type. @return string External VEVENT without a product serializer. */
	private static function series(DateTimeImmutable $start, bool $allDay): string {
		$params = $allDay ? ';VALUE=DATE' : ''; $format = $allDay ? 'Ymd' : 'Ymd\THis\Z';
		$end = $start->modify($allDay ? '+1 day' : '+1 hour');
		return "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:" . $start->format('Ymd\THis\Z') . "\nDTSTART$params:" . $start->format($format)
			. "\nDTEND$params:" . $end->format($format) . "\nRRULE:FREQ=DAILY;COUNT=4\nSUMMARY:Native split\nX-SPLIT-KEEP:external property\nEND:VEVENT";
	}
}
