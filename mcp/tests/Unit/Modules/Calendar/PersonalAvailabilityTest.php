<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCA\Mcp\Modules\Calendar\Integration\{AvailabilityResult, CalendarAvailability, EmbeddedCalDavServerFactory, SchedulingAddresses};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventExpander, EventRepository, ScopedCalendarAccess, SubscriptionStore};
use OCA\Mcp\Modules\Calendar\Reading\{AvailabilityCandidates, AvailabilityParticipants, AvailabilityQuery, AvailabilityWindow, CheckAvailabilityHandler, PersonalAvailabilityEvents, SuggestionInput, SuggestTimesHandler};
use OCA\Mcp\Platform\Dav\{Calendar, Session};
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\{PropFind, Server, SimpleCollection};
use Sabre\DAV\Xml\Property\Href;

/** Actor-only event reading, native comparison and the two availability tool contracts. */
final class PersonalAvailabilityTest extends TestCase {
	/** @return void A native shared collection keeps its owner, and only full titles and allowed items leave the reader. */
	public function testTheEffectiveExceptionCanDeclineASharedSeries(): void {
		$start = new DateTimeImmutable('next Monday 10:00', new DateTimeZone('UTC'));
		$move = $start->modify('+1 day');
		$when = $move->format('Ymd\THis\Z');
		$series = $this->event('series', $start, "SUMMARY:Planning\r\nRRULE:FREQ=DAILY;COUNT=2\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice+home@example.invalid\r\n")
			. $this->event('series', $move, "SUMMARY:Planning exception\r\nRECURRENCE-ID:$when\r\nATTENDEE;PARTSTAT=DECLINED:mailto:ALICE%2BHOME%40example.invalid\r\n");
		$objects = [
			[$this->event('owned', $start->modify('+20 minutes'), "SUMMARY:Focus\r\n")],
			[$series, $this->event('room', $move, "SUMMARY:Room booking\r\n"), $this->event('confidential', $move, "SUMMARY:Hidden budget\r\nCLASS:CONFIDENTIAL\r\n"),
				$this->event('private', $move, "SUMMARY:Hidden medical\r\nCLASS:PRIVATE\r\n"), $this->event('excluded', $move, "SUMMARY:Excluded series\r\n")],
		];
		$query = $this->query($objects, static fn ($from, $to) => [new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp(), $to->getTimestamp()]])]);
		$handler = new CheckAvailabilityHandler($query, new AvailabilityWindow());
		$first = $this->data($handler->handle('alice', $this->checkArgs($start)));
		self::assertSame([['participant' => 'alice', 'status' => 'busy']], $first['participants']);
		self::assertSame([['start' => $start->format('Y-m-d\TH:i:s\Z'), 'end' => $start->modify('+1 hour')->format('Y-m-d\TH:i:s\Z')]], $first['busy']);
		self::assertArrayNotHasKey('nextcloud_warning', $first);
		$second = $handler->handle('alice', $this->checkArgs($move));
		$data = $this->data($second);
		self::assertSame([['participant' => 'alice', 'status' => 'free']], $data['participants']);
		self::assertSame([], $data['busy']);
		self::assertSame(['Planning exception', 'Room booking', 'Event without details', 'Event without details'], array_column($data['informative'], 'title'));
		self::assertSame(['declined', 'shared_calendar', 'shared_calendar', 'shared_calendar'], array_column($data['informative'], 'reason'));
		self::assertSame([false, false, true, true], array_column($data['informative'], 'title_hidden'));
		self::assertSame(['You declined.', 'You are not a participant.', 'You are not a participant.', 'You are not a participant.'], array_column($data['informative'], 'note'));
		self::assertSame(['Meeting room', 'Meeting room', 'Meeting room', 'Meeting room'], array_column($data['informative'], 'calendar'));
		self::assertSame([['start' => $move->format('Y-m-d\TH:i:s\Z'), 'end' => $move->modify('+1 hour')->format('Y-m-d\TH:i:s\Z')]], $data['native_busy_conflicts']);
		self::assertStringContainsString('before scheduling', $data['nextcloud_warning']);
		self::assertSame($data['informative'], $second['structuredContent']['calendarAvailability']['informative']);
		self::assertStringNotContainsString('Hidden budget', json_encode($second, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString('Hidden medical', json_encode($second, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString('Excluded series', json_encode($second, JSON_THROW_ON_ERROR));

		$search = new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates());
		$suggested = $this->data($search->handle('alice', $this->suggestArgs($start)));
		self::assertSame([['start' => $move->format(DATE_ATOM), 'end' => $move->modify('+1 hour')->format(DATE_ATOM)]], $suggested['suggestions']);
		self::assertSame(2, $suggested['coverage']['examined']);
		self::assertSame($data['informative'], $suggested['informative']);
		self::assertSame($data['native_busy_conflicts'], $suggested['native_busy_conflicts']);
	}

	/** @return void A personal commitment hides only its intersection from the confirmed native-busy/personal-free range. */
	public function testConflictIsLimitedToThePersonalFreePartOfAnOccupiedWindow(): void {
		$start = new DateTimeImmutable('next Monday 10:00', new DateTimeZone('UTC'));
		$busyStart = $start->modify('+15 minutes');
		$query = $this->query([[$this->event('own', $busyStart, '')], [$this->event('room', $start, '')]],
			static fn ($from, $to) => [new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp(), $to->getTimestamp()]])]);
		$format = static fn (DateTimeImmutable $instant): string => $instant->format('Y-m-d\TH:i:s\Z');
		$result = (new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $this->checkArgs($start));
		$data = $this->data($result);
		self::assertSame('busy', $data['participants'][0]['status']);
		self::assertSame([['start' => $format($start), 'end' => $format($busyStart)]], $data['native_busy_conflicts']);
	}

	/** @return iterable<string, array{string}> Native reply states that cannot authorize a free suggestion. */
	public static function indeterminate(): iterable {
		foreach (['omitted', 'aggregate only', 'different busy periods'] as $case) yield $case => [$case];
	}

	/** @param string $case Failure of native comparison. @return void */
	#[DataProvider('indeterminate')]
	public function testIndeterminateNativeComparisonNeverOffersAFreeSlot(string $case): void {
		$start = new DateTimeImmutable('next Monday 10:00', new DateTimeZone('UTC'));
		$query = $this->query([[], [$this->event('room', $start, "SUMMARY:Room booking\r\n")]], static fn ($from, $to) => match ($case) {
			'omitted' => [],
			'aggregate only' => [new AvailabilityResult('alice@example.invalid', true)],
			'different busy periods' => [
				new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp(), $to->getTimestamp()]]),
				new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp() + 60, $to->getTimestamp()]]),
			],
		});
		$check = new CheckAvailabilityHandler($query, new AvailabilityWindow());
		$result = $check->handle('alice', $this->checkArgs($start));
		self::assertSame('unknown', $this->data($result)['participants'][0]['status']);
		self::assertSame('unknown', $result['structuredContent']['calendarAvailability']['slots'][0]['status']);
		self::assertSame([], $this->data($result)['native_busy_conflicts']);
		$suggest = new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates());
		$data = $this->data($suggest->handle('alice', $this->suggestArgs($start)));
		self::assertSame([], $data['suggestions']);
		self::assertSame(2, $data['coverage']['unknown_windows']);
	}

	/** @return void The availability grant alone cannot disclose calendars or titles. */
	public function testAvailabilityWithoutCalendarReadUsesOnlyNativeStatus(): void {
		$start = new DateTimeImmutable('next Monday 10:00', new DateTimeZone('UTC'));
		$query = $this->query([[], []], static fn () => [new AvailabilityResult('alice@example.invalid', false)], calendarRead: false);
		$data = $this->data((new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $this->checkArgs($start)));
		self::assertSame(['start', 'end', 'timezone', 'participants', 'complete'], array_keys($data));
		self::assertSame([['participant' => 'alice', 'status' => 'busy']], $data['participants']);
	}

	/**
	 * @param array{list<string>,list<string>} $objects Events in the actor's and shared calendar.
	 * @param callable $native Native-only response to the bounded query.
	 * @param bool $calendarRead Whether calendar.read is granted for the actor.
	 * @return AvailabilityQuery Real participation and expansion, with controlled native boundaries.
	 */
	private function query(array $objects, callable $native, bool $calendarRead = true): AvailabilityQuery {
		$actor = $this->createStub(IUser::class);
		$actor->method('getUID')->willReturn('alice');
		$actor->method('isEnabled')->willReturn(true);
		$actor->method('getEMailAddress')->willReturn('alice@example.invalid');
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($actor);
		$users->method('getByEmail')->willReturn([$actor]);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($actor);
		$dav = new Server([new SimpleCollection('principals', [new SimpleCollection('users', [new SimpleCollection('alice')])])]);
		$auth = new class extends AuthPlugin {
			/** @param string|null $principal Native actor principal. @return void Pin exactly as Nextcloud's embedded plugin does. */
			public function setCurrentPrincipal(?string $principal): void { $this->currentPrincipal = $principal; }
		};
		$dav->addPlugin($auth);
		$dav->on('propFind', static function (PropFind $find) use ($auth): void {
			self::assertSame('principals/users/alice', $auth->getCurrentPrincipal());
			self::assertSame('principals/users/alice', $find->getPath());
			$find->handle('{urn:ietf:params:xml:ns:caldav}calendar-user-address-set', new Href(['mailto:alice@example.invalid', 'mailto:alice+home@example.invalid']));
		});
		PersonalAvailabilityTestServer::$server = $dav;
		$container = $this->createMock(ContainerInterface::class);
		$addresses = new SchedulingAddresses($container, new EmbeddedCalDavServerFactory($container, PersonalAvailabilityTestServer::class));
		$access = $this->createMock(ScopedCalendarAccess::class);
		$access->expects($calendarRead ? self::atLeastOnce() : self::never())->method('visible')->with('alice')->willReturn([
			new Calendar(1, 'personal', 'Personal', 'alice', 'principals/users/alice', true, '/remote.php/dav/calendars/alice/personal/'),
			new Calendar(2, 'room_shared_by_bob', 'Meeting room', 'bob', 'principals/users/bob', true, '/remote.php/dav/calendars/alice/room_shared_by_bob/'),
		]);
		$store = $this->createStub(CalendarStore::class);
		$store->method('eventUrisInRange')->willReturnCallback(static fn ($id): array => array_map('strval', array_keys($objects[$id - 1])));
		$store->method('objects')->willReturnCallback(static fn ($id): array => array_map(static fn ($body) => [
			'data' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $body . "END:VCALENDAR\r\n",
		], $objects[$id - 1]));
		$rules = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([
			new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'excluded'), 1),
		], []);
		$repository = $this->createPartialMock(EventRepository::class, ['policySnapshot']);
		$repository->method('policySnapshot')->willReturn(EventRuleSnapshot::fromRaw($rules));
		$source = $this->createStub(AvailabilitySource::class);
		$source->method('checkAvailability')->willReturnCallback($native);
		$container->method('get')->willReturnMap([[Session::class, new Session($session)], [AvailabilitySource::class, $source],
			[PersonalAvailabilityEvents::class, new PersonalAvailabilityEvents($access, $store, $this->createStub(SubscriptionStore::class),
				$repository, new EventExpander(), new Classification(), $addresses)]]);
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('granted')->with('alice', 'calendar', 'read')->willReturn($calendarRead);
		return new AvailabilityQuery($policy, new AvailabilityParticipants($users), new CalendarAvailability($container), $container);
	}

	/** @param string $uid Native UID. @param DateTimeImmutable $start Exact event start. @param string $properties Additional ICS fields. @return string VEVENT component. */
	private function event(string $uid, DateTimeImmutable $start, string $properties): string {
		return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:" . $start->format('Ymd\THis\Z')
			. "\r\nDTEND:" . $start->modify('+1 hour')->format('Ymd\THis\Z') . "\r\n" . $properties . "END:VEVENT\r\n";
	}

	/** @param DateTimeImmutable $start Exact window start. @return array<string,mixed> Check arguments. */
	private function checkArgs(DateTimeImmutable $start): array {
		return ['start' => $start->format(DATE_ATOM), 'end' => $start->modify('+1 hour')->format(DATE_ATOM), 'timezone' => 'UTC', 'participants' => ['alice']];
	}

	/** @param DateTimeImmutable $start Exact first search window. @return array<string,mixed> Two checked candidate windows. */
	private function suggestArgs(DateTimeImmutable $start): array {
		return ['from' => $start->format(DATE_ATOM), 'to' => $start->modify('+1 day +1 hour')->format(DATE_ATOM), 'timezone' => 'UTC',
			'participants' => ['alice'], 'duration_minutes' => 60, 'step_minutes' => 30,
			'working_hours' => ['weekdays' => [1, 2], 'start' => '10:00', 'end' => '11:00']];
	}

	/** @param array<string,mixed> $result Tool envelope. @return array<string,mixed> Portable JSON response. */
	private function data(array $result): array {
		self::assertArrayNotHasKey('isError', $result);
		return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}
}

/** Exposes the test-owned Sabre server through the native embedded server constructor. */
final class PersonalAvailabilityTestServer {
	/** Pinned fixture installed by the current test. */
	public static Server $server;

	/** @param bool $public Constructor option of the native server. */
	public function __construct(bool $public) {}

	/** @return Server Test fixture. */
	public function getServer(): Server { return self::$server; }
}
