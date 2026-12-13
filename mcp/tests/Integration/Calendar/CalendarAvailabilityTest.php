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
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/** Existing CI cells only: real CalDAV free/busy through the authenticated MCP endpoint, without event disclosure. */
final class CalendarAvailabilityTest extends IntegrationTestCase {
	/** @var list<IUser> disposable accounts owned by this test */
	private array $actors = [];
	/** Original global service value restored after the test. */
	private ?string $service = null;

	/** @return void delete only the test accounts and restore the shared switch, even on failure */
	protected function tearDown(): void {
		foreach ($this->actors as $actor) $actor->delete();
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY)
				: $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	/** @return void real NC34/35 scheduling returns busy/free/unknown and the MCP policy only narrows it */
	public function testOneWindowReadsNativeFreeBusyWithoutChangingTheEvent(): void {
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'calendar')) {
			self::markTestSkipped('Calendar is not enabled; see cell provisioning evidence.');
		}
		[$actor, $guest] = [$this->account(), $this->account()];
		$uid = $actor->getUID();
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		$client = new McpClient(LoginFactory::basic($uid));
		$utc = new DateTimeZone('UTC');
		$zone = new DateTimeZone('America/Sao_Paulo');
		$start = new DateTimeImmutable('next Tuesday 12:00', $utc);
		$end = $start->modify('+1 hour');
		$iso = static fn (DateTimeImmutable $time): string => $time->format('Y-m-d\\TH:i:s\\Z');
		$args = ['participants' => [$guest->getUID(), 'outside@example.invalid'],
			'start' => $iso($start), 'end' => $iso($end), 'timezone' => $zone->getName()];
		self::assertFalse($client->tool('calendar_check_availability', $args)->ok(), 'availability is opt-in even though calendar.read defaults on');
		$policy->setGrant($uid, 'calendar', 'availability', true);
		$credential = LoginFactory::basic($guest->getUID());
		$path = '/remote.php/dav/calendars/' . rawurlencode($guest->getUID()) . '/personal/mcp-busy.ics';
		$ical = static fn (DateTimeImmutable $time): string => $time->format('Ymd\\THis\\Z');
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Availability proof//EN\r\nBEGIN:VEVENT\r\nUID:mcp-busy\r\n"
			. 'DTSTAMP:' . $ical(new DateTimeImmutable('now', $utc)) . "\r\nDTSTART:" . $ical($start) . "\r\nDTEND:" . $ical($end) . "\r\n"
			. "SUMMARY:Private title must stay hidden\r\nDESCRIPTION:Private description\r\nLOCATION:Private location\r\nCLASS:PRIVATE\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$headers = ['Authorization: ' . $credential->authorization()];
		$put = Http::request('PUT', Http::BASE . $path, [...$headers, 'Content-Type: text/calendar'], $ics);
		self::assertContains($put['status'], [201, 204]);
		$before = Http::request('GET', Http::BASE . $path, $headers);
		self::assertSame(200, $before['status']);
		$reply = $client->tool('calendar_check_availability', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertSame([['participant' => $guest->getUID(), 'status' => 'busy'], ['participant' => 'outside@example.invalid', 'status' => 'unknown']], $reply->json()['participants']);
		self::assertSame($start->setTimezone($zone)->format(DATE_ATOM), $reply->json()['start']);
		$view = $reply->structured()['calendarAvailability'];
		self::assertSame($zone->getName(), $view['timezone']);
		self::assertSame([['start' => $args['start'], 'end' => $args['end'],
			'localStart' => $start->setTimezone($zone)->format(DATE_ATOM),
			'localEnd' => $end->setTimezone($zone)->format(DATE_ATOM), 'status' => 'busy']], $view['slots']);
		self::assertSame(1, $view['navigation']['days']);
		self::assertStringNotContainsString($guest->getUID(), json_encode($view, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString('Private title', $reply->fingerprint());
		self::assertStringNotContainsString('Private description', $reply->fingerprint());
		self::assertStringNotContainsString('Private location', $reply->fingerprint());
		$free = $client->tool('calendar_check_availability', array_replace($args, $view['navigation']['next']));
		self::assertTrue($free->ok(), $free->describe());
		self::assertSame('free', $free->json()['participants'][0]['status']);
		self::assertSame('unknown', $free->structured()['calendarAvailability']['slots'][0]['status']);
		$until = $start->modify('+3 hours');
		$search = ['participants' => [$guest->getUID()], 'from' => $iso($start), 'to' => $iso($until),
			'timezone' => $zone->getName(), 'duration_minutes' => 60, 'step_minutes' => 30,
			'working_hours' => ['weekdays' => [(int)$start->setTimezone($zone)->format('N')],
				'start' => $start->setTimezone($zone)->format('H:i'), 'end' => $until->setTimezone($zone)->format('H:i')]];
		$suggest = $client->tool('calendar_suggest_times', $search);
		self::assertTrue($suggest->ok(), $suggest->describe());
		self::assertCount(3, $suggest->json()['suggestions']);
		self::assertSame($end->setTimezone($zone)->format(DATE_ATOM), $suggest->json()['suggestions'][0]['start']);
		self::assertSame(5, $suggest->json()['coverage']['examined']);
		self::assertFalse($suggest->json()['truncated']);
		$suggested = $suggest->structured()['calendarAvailability'];
		self::assertSame('suggest', $suggested['mode']);
		self::assertSame(['busy', 'busy', 'free', 'free', 'free'], array_column($suggested['slots'], 'status'));
		self::assertSame($iso($end), $suggested['slots'][2]['start']);
		foreach (['Private title', 'Private description', 'Private location', 'mcp-busy'] as $private) {
			self::assertStringNotContainsString($private, $suggest->fingerprint());
		}
		$unknown = $client->tool('calendar_suggest_times', array_replace($search, ['participants' => [$guest->getUID(), 'outside@example.invalid']]));
		self::assertTrue($unknown->ok(), $unknown->describe());
		self::assertSame([], $unknown->json()['suggestions']);
		self::assertSame(5, $unknown->json()['coverage']['unknown_windows']);
		$after = Http::request('GET', Http::BASE . $path, $headers);
		self::assertSame(200, $after['status']);
		self::assertSame($before['body'], $after['body'], 'free/busy does not change the event');
		$policy->setGrant($uid, 'calendar', 'create', true);
		$this->assertSelectedTimeCanBePlanned($client, $suggested['slots'][2], $zone);
		Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', $uid, 'calendar', []);
		$restricted = $client->tool('calendar_check_availability', $args);
		self::assertFalse($restricted->ok(), 'collection scope must refuse even when the native API could answer');
		self::assertSame([], $restricted->structured());
		self::assertFalse($client->tool('calendar_suggest_times', $search)->ok(), 'the same scope also refuses the suggestion tool');
	}

	/** @return void A shared-calendar reservation is informational to the recipient, and an accepted invitation occupies. */
	public function testPersonalAvailabilityUsesParticipationInReceivedCalendarShare(): void {
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'calendar')) {
			self::markTestSkipped('Calendar is not enabled; see cell provisioning evidence.');
		}
		[$actor, $owner] = [$this->account(), $this->account()];
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([$actor, $owner] as $user) {
			$policy->setEligible($user->getUID(), true);
			$policy->setConnected($user->getUID(), true);
			$policy->setGrant($user->getUID(), 'calendar', 'availability', true);
		}
		$policy->setGrant($actor->getUID(), 'calendar', 'read', true);
		$client = new McpClient(LoginFactory::basic($actor->getUID()));
		$ownerLogin = LoginFactory::basic($owner->getUID());
		$ownerClient = new McpClient($ownerLogin);
		$collection = Http::BASE . '/remote.php/dav/calendars/' . rawurlencode($owner->getUID()) . '/personal/';
		$headers = ['Authorization: ' . $ownerLogin->authorization()];
		$share = '<o:share xmlns:d="DAV:" xmlns:o="http://owncloud.org/ns"><o:set><d:href>principal:principals/users/'
			. $actor->getUID() . '</d:href></o:set></o:share>';
		$shared = Http::request('POST', $collection, [...$headers, 'Content-Type: application/xml'], $share);
		self::assertContains($shared['status'], [200, 204]);

		$start = new DateTimeImmutable('next Tuesday 12:00', new DateTimeZone('UTC'));
		$iso = static fn (DateTimeImmutable $time): string => $time->format('Y-m-d\TH:i:s\Z');
		$ical = static fn (DateTimeImmutable $time): string => $time->format('Ymd\THis\Z');
		$cases = [
			['room-booking', 'Room booking', $start, ''],
			['accepted-meeting', 'Accepted meeting', $start->modify('+1 hour'),
				'ORGANIZER;SCHEDULE-AGENT=NONE:mailto:' . $owner->getEMailAddress() . "\r\n"
				. 'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-AGENT=NONE:mailto:' . $actor->getEMailAddress() . "\r\n"],
		];
		foreach ($cases as [$uid, $title, $eventStart, $participation]) {
			$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Availability proof//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\n"
				. 'DTSTAMP:' . $ical(new DateTimeImmutable('now', new DateTimeZone('UTC'))) . "\r\nDTSTART:" . $ical($eventStart)
				. "\r\nDTEND:" . $ical($eventStart->modify('+30 minutes')) . "\r\nSUMMARY:$title\r\n$participation"
				. "END:VEVENT\r\nEND:VCALENDAR\r\n";
			$put = Http::request('PUT', $collection . $uid . '.ics', [...$headers, 'Content-Type: text/calendar', 'Schedule-Reply: F'], $ics);
			self::assertContains($put['status'], [201, 204]);
		}
		$end = $start->modify('+30 minutes');
		$outbox = Http::BASE . '/remote.php/dav/calendars/' . rawurlencode($owner->getUID()) . '/outbox/';
		self::assertFalse($this->isNativeFree($outbox, $headers, $owner, $owner, $start, $end), 'The reservation blocks the owner');
		self::assertTrue($this->isNativeFree($outbox, $headers, $owner, $actor, $start, $end), 'Native free/busy skips the transparent received share');

		$args = ['participants' => [$actor->getUID()], 'timezone' => 'UTC', 'start' => $iso($start), 'end' => $iso($end)];
		$personal = $client->tool('calendar_check_availability', $args);
		self::assertTrue($personal->ok(), $personal->describe());
		$data = $personal->json();
		self::assertSame('free', $data['participants'][0]['status']);
		self::assertSame(['Room booking'], array_column($data['informative'], 'title'));
		self::assertNotEmpty($data['informative'][0]['calendar']);
		self::assertSame([], $data['native_busy_conflicts']);
		self::assertArrayNotHasKey('nextcloud_warning', $data);

		$accepted = $client->tool('calendar_check_availability', array_replace($args, [
			'start' => $iso($start->modify('+1 hour')), 'end' => $iso($start->modify('+90 minutes')),
		]));
		self::assertTrue($accepted->ok(), $accepted->describe());
		self::assertSame('busy', $accepted->json()['participants'][0]['status']);
		self::assertSame([], $accepted->json()['informative']);
		self::assertArrayNotHasKey('nextcloud_warning', $accepted->json());

		$third = $ownerClient->tool('calendar_check_availability', $args);
		self::assertTrue($third->ok(), $third->describe());
		self::assertSame(['start', 'end', 'timezone', 'participants', 'complete'], array_keys($third->json()));
		self::assertSame('free', $third->json()['participants'][0]['status']);
		self::assertStringNotContainsString('Room booking', $third->fingerprint());
	}

	/**
	 * @param string $outbox native CalDAV scheduling endpoint
	 * @param list<string> $headers authenticated organizer's headers
	 * @param IUser $organizer account issuing the scheduling request
	 * @param IUser $attendee account whose free/busy is queried
	 * @param DateTimeImmutable $start inclusive start of the reservation
	 * @param DateTimeImmutable $end exclusive end of the reservation
	 * @return bool native availability for the requested account
	 */
	private function isNativeFree(string $outbox, array $headers, IUser $organizer, IUser $attendee, DateTimeImmutable $start, DateTimeImmutable $end): bool {
		$request = new VCalendar();
		$request->METHOD = 'REQUEST';
		$request->add('VFREEBUSY', [
			'UID' => 'mcp-share-freebusy',
			'DTSTART' => $start,
			'DTEND' => $end,
			'ORGANIZER' => 'mailto:' . $organizer->getEMailAddress(),
			'ATTENDEE' => 'mailto:' . $attendee->getEMailAddress(),
		]);
		$response = Http::request('POST', $outbox, [...$headers, 'Content-Type: text/calendar'], $request->serialize());
		$request->destroy();
		self::assertSame(200, $response['status'], $response['body']);
		$xml = new \SimpleXMLElement($response['body']);
		$status = $xml->xpath('//*[local-name()="request-status"]');
		self::assertCount(1, $status);
		self::assertSame('2.0;Success', (string)$status[0]);
		$data = $xml->xpath('//*[local-name()="calendar-data"]');
		self::assertCount(1, $data);
		$calendar = Reader::read((string)$data[0]);
		try {
			return $calendar->VFREEBUSY->isFree($start, $end);
		} finally {
			$calendar->destroy();
		}
	}

	/**
	 * @param McpClient $client authenticated actor's client
	 * @param array{start:string,end:string,localStart:string,localEnd:string,status:string} $slot selection returned by the agenda
	 * @param DateTimeZone $zone explicitly requested display zone
	 * @return void the same instants pass through a separate preview and confirmed call
	 */
	private function assertSelectedTimeCanBePlanned(McpClient $client, array $slot, DateTimeZone $zone): void {
		$calendar = '/remote.php/dav/calendars/' . rawurlencode($client->uid()) . '/personal/';
		$args = ['calendar' => $calendar, 'summary' => 'Selected time', 'timeZone' => $zone->getName(),
			'start' => $slot['localStart'], 'end' => $slot['localEnd']];
		$window = ['calendar' => $calendar, 'from' => $slot['start'], 'to' => $slot['end']];
		$plan = $client->tool('calendar_create_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertTrue($plan->structured()['requiresConfirmation']);
		self::assertSame('calendar_create_event', $plan->structured()['action']);
		$preview = $plan->structured()['after'];
		foreach (['start', 'end'] as $boundary) {
			self::assertSame(strtotime($slot[$boundary]), strtotime($preview[$boundary]));
		}
		$before = $client->tool('calendar_list_events', $window);
		self::assertTrue($before->ok(), $before->describe());
		self::assertSame([], $before->json());
		$created = $client->write('calendar_create_event', $args);
		self::assertTrue($created->ok(), $created->describe());
		$after = $client->tool('calendar_list_events', $window);
		self::assertTrue($after->ok(), $after->describe());
		self::assertSame([$created->json()['uid']], array_column($after->json(), 'uid'));
	}

	/** @return IUser freshly provisioned local account, never a shared fixture identity */
	private function account(): IUser {
		$uid = 'mcp-it-freebusy-' . bin2hex(random_bytes(4));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		$this->actors[] = $user;
		$user->setSystemEMailAddress($uid . '@example.invalid');
		Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($user));
		return $user;
	}
}
