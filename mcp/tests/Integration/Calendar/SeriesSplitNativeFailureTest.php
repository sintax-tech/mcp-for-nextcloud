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
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Editing\SeriesSplitDraft;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository};
use OCA\Mcp\Modules\Calendar\Writing\{CalendarDav, SeriesSplitReadback, SeriesSplitReadmission, SeriesSplitWrite};
use OCA\Mcp\Platform\Dav\DavResult;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\{IUser, IUserManager, IUserSession, Server};
use PHPUnit\Framework\Attributes\{DataProvider, Group};

/** Local port decorators over the real native pipeline, with independent HTTP GETs; never replaces HTTP DI or the EX gate. */
#[Group('calendar')]
final class SeriesSplitNativeFailureTest extends IntegrationTestCase {
	/** Disposable accounts and collection. */
	private ?RecurringCalendarScene $scene = null;
	/** Session restored after the local, explicitly authenticated effect invocation. */
	private ?IUser $previous = null;

	/** @return void Real production admission and original series, with an explicit split grant. */
	protected function setUp(): void {
		parent::setUp(); $this->previous = Server::get(IUserSession::class)->getUser();
		$this->scene = new RecurringCalendarScene(); $this->scene->open();
		Server::get(GrantPolicy::class)->setGrant($this->scene->owner, 'calendar', 'series.split', true);
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($this->scene->owner));
	}

	/** @return void No session, account or collection from this test survives. */
	protected function tearDown(): void {
		try { Server::get(IUserSession::class)->setUser($this->previous); $this->scene?->close(); }
		finally { parent::tearDown(); }
	}

	/** @return iterable<string, array{string, string, int, string, bool}> Fault, aggregate status, attempts, old write state, whether truncation persisted. */
	public static function frontiers(): iterable {
		yield 'refused before first delegate' => ['reject-new', 'rejected', 1, 'notAttempted', false];
		yield 'first response lost after native write' => ['lost-new', 'uncertain', 1, 'notAttempted', false];
		yield 'first read unavailable after native write' => ['read-new', 'partial', 1, 'notAttempted', false];
		yield 'ETag changed before readmission' => ['race-admission', 'partial', 1, 'notAttempted', false];
		yield 'real If-Match race on second write' => ['race-old', 'partial', 2, 'rejected', false];
		yield 'second response lost after native write' => ['lost-old', 'uncertain', 2, 'uncertain', true];
		yield 'final read unavailable after native write' => ['read-old', 'partial', 2, 'accepted', true];
	}

	/** @param string $fault Exact local boundary. @param string $status Expected receipt. @param int $attempts One or two, never a retry. @param string $oldState Expected second-write state. @param bool $truncated Whether independent GET must prove the second write persisted. @return void Native side effects survive response loss; a rejected or unverified first stage cannot truncate the original. */
	#[DataProvider('frontiers')]
	public function testSurvivingNativeEffectsHaveHonestReceipts(string $fault, string $status, int $attempts, string $oldState, bool $truncated): void {
		$scene = $this->scene; $start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+21 days')->setTime(10, 0);
		$created = $scene->client->write('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Failure boundaries',
			'start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timeZone' => 'UTC',
			'recurrence' => ['frequency' => 'DAILY', 'count' => 4]]);
		self::assertTrue($created->ok(), $created->describe()); $uid = $created->json()['uid']; $before = $scene->get($uid);
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'splitFrom' => $start->modify('+2 days')->format(DATE_ATOM), 'etag' => $before['etag']];
		// The actual prepare and its production EX gate must admit this series. A closed gate fails
		// here; the test never substitutes a permissive gate or fabricates a prepared context.
		$prepared = Server::get(GrantPolicy::class)->within($scene->owner,
			fn () => Server::get(SeriesSplitDraft::class)->prepare($args, $scene->owner));
		self::assertInstanceOf(PreparedCalendarWrite::class, $prepared); self::assertNotNull($prepared->split);
		$native = Server::get(CalendarDav::class); $calls = []; $conflictStatus = null;
		$dav = $this->createMock(CalendarDav::class);
		foreach (['delete', 'move', 'mkcalendar', 'deleteCalendar', 'probeWrite'] as $method) { $dav->expects(self::never())->method($method); }
		$dav->method('put')->willReturnCallback(function (...$parameters) use ($native, $fault, &$calls): DavResult {
			$calls[] = ['put', $parameters[2]];
			if ($fault === 'reject-new') { throw new CalendarException('local pre-delegate refusal', 412); }
			$result = $native->put(...$parameters);
			if ($fault === 'lost-new') { throw new \RuntimeException('response lost after one delegate'); }
			return $result;
		});
		$dav->method('update')->willReturnCallback(function (...$parameters) use ($native, $scene, $before, $uid, $fault, &$calls, &$conflictStatus): DavResult {
			$calls[] = ['update', $parameters[2]];
			if ($fault === 'race-old') {
				$external = $scene->request('PUT', $scene->path($uid), str_replace('Failure boundaries', 'Concurrent native edit', $before['body']),
					['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
				self::assertSame(204, $external['status']);
			}
			try { $result = $native->update(...$parameters); }
			catch (CalendarException $error) { $conflictStatus = $error->getCode(); throw $error; }
			if ($fault === 'lost-old') { throw new \RuntimeException('response lost after one delegate'); }
			return $result;
		});
		$store = Server::get(CalendarStore::class); $reads = $this->createMock(CalendarStore::class);
		$observedReads = [];
		$reads->method('object')->willReturnCallback(static function (int $id, string $uri) use ($store, $prepared, $fault, $scene, $before, $uid, &$observedReads): ?array {
			$observedReads[] = $uri;
			if ($fault === 'race-admission' && $uri === $prepared->split->uri) {
				$external = $scene->request('PUT', $scene->path($uid), str_replace('Failure boundaries', 'Concurrent native edit', $before['body']),
					['Content-Type: text/calendar', 'If-Match: ' . $before['etag'], 'X-NC-Scheduling: false']);
				self::assertSame(204, $external['status']);
			}
			if (($fault === 'read-new' && $uri === $prepared->split->uri) || ($fault === 'read-old' && $uri === $prepared->before->uri)) {
				throw new \RuntimeException('local read interruption');
			}
			return $store->object($id, $uri);
		});
		$admission = Server::get(SeriesSplitReadmission::class);
		$writer = new SeriesSplitWrite($dav, new SeriesSplitReadback($reads, Server::get(EventRepository::class), new Classification(), $admission), $admission);
		$result = Server::get(GrantPolicy::class)->within($scene->owner,
			fn (): array => $writer->write($prepared->source, $prepared->before, $prepared->after, $prepared->split, $args, $scene->owner));
		self::assertTrue($result['isError']); $item = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($status, $item['splitReceipt']['status']); self::assertSame($oldState, $item['splitReceipt']['oldSeries']['write']);
		self::assertFalse($item['splitReceipt']['automaticRetry']); self::assertCount($attempts, $calls);
		if (in_array($fault, ['lost-new', 'lost-old'], true)) {
			$stage = $fault === 'lost-new' ? 'newSeries' : 'oldSeries';
			self::assertSame('uncertain', $item['splitReceipt'][$stage]['write']);
			self::assertSame('verified', $item['splitReceipt'][$stage]['readback']);
			self::assertCount($attempts, $observedReads);
		}
		if ($fault === 'race-admission') {
			self::assertFalse($item['splitReceipt']['detailsOmitted']);
			self::assertSame($prepared->split->uid, $item['splitReceipt']['newSeries']['uid']);
		}
		self::assertSame($fault === 'reject-new' ? 404 : 200, $scene->request('GET', $scene->path($prepared->split->uid))['status']);
		$after = $scene->get($uid);
		if ($truncated) { self::assertNotSame($before['body'], $after['body']); self::assertStringContainsString('UNTIL=', $after['body']); }
		elseif (in_array($fault, ['race-old', 'race-admission'], true)) {
			self::assertSame($fault === 'race-old' ? 412 : null, $conflictStatus); self::assertStringContainsString('Concurrent native edit', $after['body']);
		}
		else { self::assertSame($before['body'], $after['body']); self::assertSame($before['etag'], $after['etag']); }
		$newGet = $scene->request('GET', $scene->path($prepared->split->uid));
		file_put_contents('/tmp/mcp-it-observations.txt', '[rc6b-native-boundary] ' . json_encode([
			'fault' => $fault, 'calls' => $calls, 'observedReads' => $observedReads, 'receipt' => $item, 'oldBefore' => $before['body'], 'oldAfter' => $after['body'],
			'newGet' => ['status' => $newGet['status'], 'body' => $newGet['body']],
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
	}
}
