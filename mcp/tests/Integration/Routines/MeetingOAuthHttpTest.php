<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Routines;

use Closure;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{McpClient, NativeCalendarObjects, OAuthWriteLifecycle};
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCA\Mcp\Tests\Integration\Talk\{OAuthTalkFixture, OAuthTalkTestCase};
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\VObject\Reader;

/** Meeting through actual HTTP OAuth: native room, agenda and VEVENT, with each subordinate grant revalidated. */
#[Group('talk')]
#[Group('calendar')]
final class MeetingOAuthHttpTest extends OAuthTalkTestCase {
	/** @return void One approved room/agenda/event; preflight grant loss or another private calendar has no effect. */
	public function testOAuthMeetingHasExactlyTheNativeRoomAgendaAndEvent(): void {
		$apps = Server::get(IAppManager::class);
		self::assertTrue($apps->isEnabledForUser('calendar', $this->user), 'The official Q3 cell must provision Calendar');
		$apps->loadApp('calendar');
		$this->withTalk(function (McpClient $client, string $other, string $common, string $private, Closure $talkSnapshot): void {
			$calendars = [];
			$failure = null;
			try {
				foreach ([$this->uid, $other] as $uid) { Server::get(IUserManager::class)->get($uid)->setSystemEMailAddress($uid . '@example.com'); }
				$backend = Server::get(CalDavBackend::class);
				$paths = [];
				foreach ([$this->uid, $other] as $uid) {
					$uri = 'q3-meeting-' . bin2hex(random_bytes(5));
					$calendars[] = (int)$backend->createCalendar('principals/users/' . $uid, $uri, [
						'{DAV:}displayname' => $uri, '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
					]);
					$paths[] = '/remote.php/dav/calendars/' . rawurlencode($uid) . '/' . $uri . '/';
				}
				$backend->createCalendarObject($calendars[1], 'private.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Q3 native fixture//EN\r\nBEGIN:VEVENT\r\nUID:q3-private-" . $other . "\r\nDTSTAMP:20261201T120000Z\r\nDTSTART:20310601T090000Z\r\nDTEND:20310601T100000Z\r\nSUMMARY:Q3 private event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
				$privateCalendarBefore = NativeCalendarObjects::read($calendars[1]);
				$privateRoomBefore = hash('sha256', json_encode([OAuthTalkFixture::messages($private), OAuthTalkFixture::attendees($private)], JSON_THROW_ON_ERROR));
				$snapshot = fn (): array => [$talkSnapshot(), array_map(NativeCalendarObjects::read(...), $calendars)];
				$policy = Server::get(GrantPolicy::class);
				foreach ([['routines', 'meeting'], ['talk', 'create'], ['talk', 'reply'], ['calendar', 'create']] as [$module, $operation]) { $policy->setGrant($this->uid, $module, $operation, true); }
				$args = ['title' => 'Q3 ' . $this->uid . ' meeting', 'participants' => [$other], 'agenda' => "Q3 agenda\nOpening and next steps", 'calendar' => $paths[0],
					'start' => '2031-06-01T14:00:00Z', 'end' => '2031-06-01T15:00:00Z', 'description' => 'Q3 meeting description', 'send_invitations' => false];
				foreach ([['talk', 'create'], ['talk', 'reply'], ['calendar', 'create']] as [$module, $operation]) {
					$before = $snapshot();
					$plan = $client->tool('routines_create_meeting', $args);
					self::assertTrue($plan->ok(), $plan->describe());
					self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
					self::assertSame($before, $snapshot());
					$policy->setGrant($this->uid, $module, $operation, false);
					try {
						$refused = $client->tool('routines_create_meeting', $args + ['confirm' => true]);
						OAuthRefusal::tool($refused);
						self::assertSame('refused', $refused->json()['status']);
						self::assertSame(['room', 'agenda', 'event'], $refused->json()['not_done']);
						self::assertSame(['not_started', 'not_started', 'not_started'], array_column($refused->json()['steps'], 'status'));
						self::assertSame($before, $snapshot(), $module . '.' . $operation . ': no room, message or calendar write');
					} finally { $policy->setGrant($this->uid, $module, $operation, true); }
				}
				$before = $snapshot();
				OAuthRefusal::tool($client->tool('routines_create_meeting', ['calendar' => $paths[1]] + $args));
				self::assertSame($before, $snapshot());
				$beforeRooms = count(OAuthTalkFixture::ownedRooms([$this->uid, $other]));
				$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('routines_create_meeting', $args, 'routines', 'meeting', $snapshot)->json();
				self::assertSame('completed', $done['status']);
				self::assertSame([], $done['not_done']);
				self::assertSame(['room', 'agenda', 'event'], array_column($done['steps'], 'step'));
				self::assertSame(['applied', 'applied', 'applied'], array_column($done['steps'], 'status'));
				[$roomStep, $agendaStep, $eventStep] = $done['steps'];
				$token = $roomStep['ids']['conversation_token'];
				$rooms = OAuthTalkFixture::ownedRooms([$this->uid, $other]);
				self::assertCount($beforeRooms + 1, $rooms);
				$room = array_values(array_filter($rooms, static fn (array $r): bool => $r['token'] === $token));
				self::assertCount(1, $room);
				self::assertSame($args['title'], $room[0]['name']);
				self::assertSame(\OCA\Talk\Room::TYPE_GROUP, (int)$room[0]['type']);
				self::assertEqualsCanonicalizing([$this->uid, $other], array_column(OAuthTalkFixture::attendees($token), 'actor_id'));
				$agenda = array_values(array_filter(OAuthTalkFixture::messages($token), static fn (array $m): bool => $m['message'] === $args['agenda']));
				self::assertCount(1, $agenda);
				self::assertSame($this->uid, $agenda[0]['actor_id']);
				self::assertSame((int)$agendaStep['ids']['messageId'], (int)$agenda[0]['id']);
				$objects = NativeCalendarObjects::read($calendars[0]);
				self::assertCount(1, $objects);
				$event = Reader::read(reset($objects)['calendardata'])->VEVENT;
				self::assertSame($eventStep['ids']['uid'], (string)$event->UID);
				self::assertSame($args['title'], (string)$event->SUMMARY);
				self::assertSame($args['description'], (string)$event->DESCRIPTION);
				self::assertSame($args['start'], $event->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
				self::assertSame($args['end'], $event->DTEND->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
				self::assertSame('mailto:' . $this->uid . '@example.com', (string)$event->ORGANIZER);
				self::assertSame(['mailto:' . $other . '@example.com'], array_map(static fn ($a): string => (string)$a, array_values($event->select('ATTENDEE'))));
				self::assertSame($roomStep['url'], (string)$event->LOCATION);
				self::assertTrue(str_ends_with((string)$event->LOCATION, '/call/' . $token), 'The native event points to the exact newly created room');
				self::assertSame($privateCalendarBefore, NativeCalendarObjects::read($calendars[1]));
				self::assertSame($privateRoomBefore, hash('sha256', json_encode([OAuthTalkFixture::messages($private), OAuthTalkFixture::attendees($private)], JSON_THROW_ON_ERROR)), 'Private native room is unchanged');
			} catch (\Throwable $error) { $failure = $error; throw $error; }
			finally {
				$cleanupFailure = null;
				foreach ($calendars as $id) {
					try { Server::get(CalDavBackend::class)->deleteCalendar($id, true); }
					catch (\Throwable $error) {
						$cleanupFailure ??= $error;
						@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 meeting calendar cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
					}
				}
				if ($failure === null && $cleanupFailure !== null) { throw $cleanupFailure; }
			}
		});
	}
}
