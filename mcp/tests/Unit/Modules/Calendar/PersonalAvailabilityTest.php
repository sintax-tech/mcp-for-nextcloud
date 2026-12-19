<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\{CollectionExclusions, CollectionIdentity};
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCA\Mcp\Modules\Calendar\Integration\{AvailabilityResult, CalendarAvailability, EmbeddedCalDavServerFactory, SchedulingAddresses};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, CalendarStore, Classification, EventExpander, EventRepository, ScopedCalendarAccess, SubscriptionAccess, SubscriptionStore};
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
			[$series, $this->event('room', $move, "SUMMARY:Room booking\r\n"), $this->event('confidential', $move, "SUMMARY:Hidden budget\r\nCLASS:CONFIDENTIAL\r\n")],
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
		self::assertSame(['Planning exception', 'Room booking', 'Event without details'], array_column($data['informative'], 'title'));
		self::assertSame(['declined', 'shared_calendar', 'shared_calendar'], array_column($data['informative'], 'reason'));
		self::assertSame([false, false, true], array_column($data['informative'], 'title_hidden'));
		self::assertSame(['You declined.', 'You are not a participant.', 'You are not a participant.'], array_column($data['informative'], 'note'));
		self::assertSame(['Meeting room', 'Meeting room', 'Meeting room'], array_column($data['informative'], 'calendar'));
		self::assertSame([['start' => $move->format('Y-m-d\TH:i:s\Z'), 'end' => $move->modify('+1 hour')->format('Y-m-d\TH:i:s\Z')]], $data['native_busy_conflicts']);
		self::assertStringContainsString('before scheduling', $data['nextcloud_warning']);
		self::assertSame($data['informative'], $second['structuredContent']['calendarAvailability']['informative']);
		self::assertStringNotContainsString('Hidden budget', json_encode($second, JSON_THROW_ON_ERROR));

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

	/** @return iterable<string, array{string, bool, bool}> A held-back item or an inaccessible owned calendar. */
	public static function exclusions(): iterable {
		yield 'excluded event' => ['excluded', true, true];
		yield 'excluded collection' => ['own-meeting', false, true];
		yield 'owned collection outside scope' => ['own-meeting', true, false];
	}

	/** @param string $uid Native event ID. @param bool $showOwn Whether collection policy exposes the actor's calendar.
	 * @param bool $scopeOwn Whether the actor's calendar is in scope. @return void
	 */
	#[DataProvider('exclusions')]
	public function testOverlappingExcludedTimeBlocksBothTools(string $uid, bool $showOwn, bool $scopeOwn): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$room = $this->event('visible-room', $start, "SUMMARY:Room booking\r\n");
		$query = $this->query([[$this->event($uid, $start, "SUMMARY:Private commitment\r\n")], [$room]],
			$this->busyFirstDay($start), showOwn: $showOwn, failRead: !$showOwn || !$scopeOwn, scopeOwn: $scopeOwn);
		$check = new CheckAvailabilityHandler($query, new AvailabilityWindow());
		$result = $check->handle('alice', $this->checkArgs($start));
		$data = $this->data($result);
		self::assertSame('busy', $data['participants'][0]['status']);
		self::assertSame([], $data['busy']);
		self::assertSame(['Room booking'], array_column($data['informative'], 'title'));
		self::assertSame([], $data['native_busy_conflicts']);
		self::assertArrayNotHasKey('nextcloud_warning', $data);
		self::assertStringNotContainsString('Private commitment', json_encode($result, JSON_THROW_ON_ERROR));
		$suggest = new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates());
		$suggested = $this->data($suggest->handle('alice', $this->suggestArgs($start)));
		self::assertSame([['start' => $start->modify('+1 day')->format(DATE_ATOM), 'end' => $start->modify('+1 day +1 hour')->format(DATE_ATOM)]], $suggested['suggestions']);
		self::assertSame([], $suggested['native_busy_conflicts']);
		self::assertArrayNotHasKey('nextcloud_warning', $suggested);
	}

	/** @return iterable<string, array{string, bool}> Hidden source shapes, including a UID that matches a policy exclusion. */
	public static function hiddenSharedEvents(): iterable {
		yield 'private event' => ['private', false];
		yield 'private event matching an exclusion' => ['excluded', false];
		yield 'private override of a public series' => ['mixed', true];
	}

	/** @param string $uid Hidden event identity. @param bool $recurring Whether the hidden event is an override.
	 * @return void The hidden event cannot change any visible result.
	 */
	#[DataProvider('hiddenSharedEvents')]
	public function testPrivateSharedEventLeavesBothToolResultsIdenticalToTheRoomAlone(string $uid, bool $recurring): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$hidden = "SUMMARY:Hidden medical\r\nCLASS:PRIVATE\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.invalid\r\n";
		$master = '';
		if ($recurring) {
			$master = $this->event($uid, $start->modify('-1 day'), "RRULE:FREQ=DAILY;COUNT=2\r\n");
			$hidden .= 'RECURRENCE-ID:' . $start->format('Ymd\THis\Z') . "\r\n";
		}
		$event = $master . $this->event($uid, $start, $hidden, $start->modify('+30 minutes'));
		$room = $this->event('visible-room', $start, "SUMMARY:Room booking\r\n");
		$native = static fn ($from, $to) => [new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp(), $to->getTimestamp()]])];
		$checkArgs = $this->checkArgs($start);
		$suggestArgs = array_replace($this->suggestArgs($start), ['duration_minutes' => 30, 'to' => $checkArgs['end']]);
		$run = function (array $shared) use ($native, $checkArgs, $suggestArgs): array {
			$query = $this->query([[], $shared], $native);
			return [
				(new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $checkArgs),
				(new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates()))->handle('alice', $suggestArgs),
			];
		};
		[$roomCheck, $roomSuggest] = $run([$room]);
		[$privateCheck, $privateSuggest] = $run([$event, $room]);
		$reference = $this->data($roomCheck);
		self::assertSame('free', $reference['participants'][0]['status']);
		self::assertSame(['Room booking'], array_column($reference['informative'], 'title'));
		self::assertArrayHasKey('nextcloud_warning', $reference);
		self::assertSame(['free', 'free'], array_column($roomSuggest['structuredContent']['calendarAvailability']['slots'], 'status'));
		self::assertSame($roomCheck, $privateCheck);
		self::assertSame($roomSuggest, $privateSuggest);
	}

	/** @return void A moved excluded occurrence uses its effective span without publishing its boundaries as conflict edges. */
	public function testWithheldExceptionSuppressesItsNativePeriodAndLeavesAnUnrelatedPeriod(): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$other = $start->modify('+90 minutes');
		$end = $start->modify('+2 hours');
		$master = $this->event('series', $start->modify('-1 day'), "RRULE:FREQ=DAILY;COUNT=2\r\n");
		$override = $this->event('series', $start->modify('+15 minutes'),
			'RECURRENCE-ID:' . $start->format('Ymd\THis\Z') . "\r\nSUMMARY:Private exception\r\n");
		$exclusion = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'series'), OccurrenceRecurrenceId::instant($start));
		$query = $this->query([[$master . $override], [$this->event('room1', $start, ''), $this->event('room2', $other, '')]],
			static fn () => [new AvailabilityResult('alice@example.invalid', false, [
				[$start->getTimestamp(), $start->modify('+1 hour')->getTimestamp()],
				[$other->getTimestamp(), $end->getTimestamp()],
			])], occurrenceExclusion: $exclusion);
		$args = array_replace($this->checkArgs($start), ['end' => $end->format(DATE_ATOM)]);
		$result = (new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $args);
		$data = $this->data($result);
		self::assertSame('busy', $data['participants'][0]['status']);
		self::assertSame([], $data['busy']);
		self::assertSame([['start' => $other->format('Y-m-d\TH:i:s\Z'), 'end' => $end->format('Y-m-d\TH:i:s\Z')]], $data['native_busy_conflicts']);
		self::assertStringNotContainsString('Private exception', json_encode($result, JSON_THROW_ON_ERROR));
	}

	/** @return void An all-day holiday from a subscribed ICS feed is informational even though the subscription has the actor's principal. */
	public function testAllDayHolidayInSubscriptionDoesNotBlockTheActor(): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$holiday = "BEGIN:VEVENT\r\nUID:holiday\r\nSUMMARY:Holiday\u{200B}\u{E0041}\u{202E}\u{2028}\r\nDTSTART;VALUE=DATE:" . $start->format('Ymd')
			. "\r\nDTEND;VALUE=DATE:" . $start->modify('+1 day')->format('Ymd') . "\r\nEND:VEVENT\r\n";
		$query = $this->query([[], [], [$holiday]], $this->busyFirstDay($start));
		$data = $this->data((new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $this->checkArgs($start)));
		self::assertSame('free', $data['participants'][0]['status']);
		self::assertSame(['Holiday�'], array_column($data['informative'], 'title'));
		self::assertSame(['Holidays'], array_column($data['informative'], 'calendar'));
		self::assertCount(1, $data['native_busy_conflicts']);
	}

	/** @return void Scheduling copies of one original occurrence collapse to the actor's copy, while another original occurrence survives. */
	public function testDeclinedCopiesPreferOwnCalendarByOriginalRecurrenceId(): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$next = $start->modify('+1 day');
		$declined = "ATTENDEE;PARTSTAT=DECLINED:mailto:alice@example.invalid\r\n";
		$master = $this->event('series', $start, "RRULE:FREQ=DAILY;COUNT=2\r\n" . $declined);
		$rid = 'RECURRENCE-ID:' . $start->format('Ymd\THis\Z') . "\r\n";
		$shared = $master . $this->event('series', $start, $rid . "SUMMARY:Shared copy\r\n" . $declined);
		$own = $master . $this->event('series', $start->modify('+15 minutes'), $rid . "SUMMARY:My copy\r\n" . $declined);
		$query = $this->query([[$own], [$shared]], static fn () => [new AvailabilityResult('alice@example.invalid', true, [])]);
		$suggest = new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates());
		$data = $this->data($suggest->handle('alice', $this->suggestArgs($start)));
		self::assertSame(['My copy', ''], array_column($data['informative'], 'title'));
		self::assertSame([false, false], array_column($data['informative'], 'title_hidden'));
		self::assertSame(['Personal', 'Personal'], array_column($data['informative'], 'calendar'));
		self::assertSame([$start->modify('+15 minutes')->format('Y-m-d\TH:i:s\Z'), $next->format('Y-m-d\TH:i:s\Z')], array_column($data['informative'], 'start'));
	}

	/** @return void An unreadable personal snapshot omits details in text and the card and provides no suggestions. */
	public function testFailedPersonalReadOmitsListsInBothTools(): void {
		$start = new DateTimeImmutable('next Monday 10:00 UTC');
		$query = $this->query([[], [$this->event('room', $start, "SUMMARY:Room booking\r\n")]],
			static fn () => [new AvailabilityResult('alice@example.invalid', true, [])], failRead: true);
		$check = (new CheckAvailabilityHandler($query, new AvailabilityWindow()))->handle('alice', $this->checkArgs($start));
		$suggest = (new SuggestTimesHandler($query, new SuggestionInput(new AvailabilityWindow()), new AvailabilityCandidates()))
			->handle('alice', $this->suggestArgs($start));
		foreach ([$check, $suggest] as $result) {
			$body = $this->data($result);
			$view = $result['structuredContent']['calendarAvailability'];
			foreach (['busy', 'informative', 'native_busy_conflicts'] as $field) {
				self::assertArrayNotHasKey($field, $body);
				self::assertArrayNotHasKey($field, $view);
			}
			self::assertSame(['unknown'], array_values(array_unique(array_column($view['slots'], 'status'))));
		}
		self::assertSame([], $this->data($suggest)['suggestions']);
	}

	/** @param DateTimeImmutable $start First checked instant. @return callable Native response reports the first day as busy. */
	private function busyFirstDay(DateTimeImmutable $start): callable {
		return static fn ($from, $to) => $from == $start
			? [new AvailabilityResult('alice@example.invalid', false, [[$from->getTimestamp(), $to->getTimestamp()]])]
			: [new AvailabilityResult('alice@example.invalid', true, [])];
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
	 * @param array{list<string>,list<string>,2?:list<string>} $objects Events in the actor's, shared and optional subscribed calendars.
	 * @param callable $native Native-only response to the bounded query.
	 * @param bool $calendarRead Whether calendar.read is granted for the actor.
	 * @param bool $showOwn Whether collection policy exposes the actor's calendar.
	 * @param bool $failRead Whether the native reader fails after a readable shared calendar.
	 * @param bool $scopeOwn Whether the actor's calendar is in scope.
	 * @param OccurrenceExclusionIdentity|null $occurrenceExclusion An additional rule targeting an original occurrence.
	 * @return AvailabilityQuery Real participation and expansion, with controlled native boundaries.
	 */
	private function query(
		array $objects, callable $native, bool $calendarRead = true, bool $showOwn = true, bool $failRead = false,
		bool $scopeOwn = true, ?OccurrenceExclusionIdentity $occurrenceExclusion = null,
	): AvailabilityQuery {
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
		$store = $this->createStub(CalendarStore::class);
		$subscriptions = $this->createStub(SubscriptionStore::class);
		if (isset($objects[2])) {
			$subscriptions->method('subscriptionsForPrincipal')->willReturn([
				['id' => 3, 'uri' => 'holidays', 'displayName' => 'Holidays', 'sourceHost' => null, 'lastUpdated' => null],
			]);
		}
		foreach ([$store, $subscriptions] as $reader) {
			$reader->method('eventUrisInRange')->willReturnCallback(static fn ($id): array => array_map('strval', array_keys($objects[$id - 1])));
			$reader->method('objects')->willReturnCallback(static function ($id) use ($objects, $failRead): array {
				if ($failRead && $id === 1) throw new \RuntimeException('Native reader unavailable');
				return array_map(static fn ($body) => [
					'data' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $body . "END:VCALENDAR\r\n",
				], $objects[$id - 1]);
			});
		}
		$rules = [
			new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'excluded'), 1),
		];
		if ($occurrenceExclusion !== null) $rules[] = new EventExclusionRule(str_repeat('b', 32), $occurrenceExclusion, 2);
		$document = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode($rules, []);
		$repository = $this->createPartialMock(EventRepository::class, ['policySnapshot']);
		$repository->method('policySnapshot')->willReturn(EventRuleSnapshot::fromRaw($document));
		$source = $this->createStub(AvailabilitySource::class);
		$source->method('checkAvailability')->willReturnCallback($native);
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('granted')->with('alice', 'calendar', 'read')->willReturn($calendarRead);
		$access = $this->calendarAccess($subscriptions, $policy, $calendarRead, $showOwn, $scopeOwn);
		$container->method('get')->willReturnMap([[Session::class, new Session($session)], [AvailabilitySource::class, $source],
			[PersonalAvailabilityEvents::class, new PersonalAvailabilityEvents($access, $store, $subscriptions,
				$repository, new EventExpander(), new Classification(), $addresses)]]);
		return new AvailabilityQuery($policy, new AvailabilityParticipants($users), new CalendarAvailability($container), $container);
	}

	/**
	 * @param SubscriptionStore $subscriptions Native subscription fixture.
	 * @param GrantPolicy $policy Actor's read grant.
	 * @param bool $calendarRead Whether the tools may reach native calendar metadata.
	 * @param bool $showOwn Whether collection policy exposes the actor's calendar.
	 * @param bool $scopeOwn Whether the actor's calendar is in scope.
	 * @return ScopedCalendarAccess Real scope and exclusion filtering over native calendar fixtures.
	 */
	private function calendarAccess(SubscriptionStore $subscriptions, GrantPolicy $policy, bool $calendarRead, bool $showOwn, bool $scopeOwn): ScopedCalendarAccess {
		$native = $this->createMock(CalendarAccess::class);
		$native->expects($calendarRead ? self::atLeastOnce() : self::never())->method('visible')->with('alice', 'VEVENT')->willReturn([
			new Calendar(2, 'room_shared_by_bob', 'Meeting room', 'bob', 'principals/users/bob', true, '/remote.php/dav/calendars/alice/room_shared_by_bob/'),
			new Calendar(1, 'personal', 'Personal', 'alice', 'principals/users/alice', true, '/remote.php/dav/calendars/alice/personal/'),
		]);
		$scope = $this->createStub(ScopeReader::class);
		$scope->method('inScope')->willReturnCallback(static fn ($user, $module, $id) => $scopeOwn || $id !== '1');
		$excluded = $this->createStub(CollectionExclusions::class);
		$excluded->method('snapshot')->willReturn($showOwn ? [] : [(new CollectionIdentity('calendar.collection', '1'))->key() => true]);
		return new ScopedCalendarAccess($native, $scope, new SubscriptionAccess($subscriptions, $policy, $scope), $excluded);
	}

	/** @param string $uid Native UID. @param DateTimeImmutable $start Exact event start. @param string $properties Additional ICS fields.
	 * @param DateTimeImmutable|null $end Exact event end, defaulting to an hour after the start. @return string VEVENT component.
	 */
	private function event(string $uid, DateTimeImmutable $start, string $properties, ?DateTimeImmutable $end = null): string {
		return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:" . $start->format('Ymd\THis\Z')
			. "\r\nDTEND:" . ($end ?? $start->modify('+1 hour'))->format('Ymd\THis\Z') . "\r\n" . $properties . "END:VEVENT\r\n";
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
