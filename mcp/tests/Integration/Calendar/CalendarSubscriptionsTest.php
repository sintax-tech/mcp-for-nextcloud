<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient};
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Sabre\DAV\Xml\Property\Href;

/** Native NC34/35 subscription cache proof; fixture seeding uses native APIs with no external network. */
final class CalendarSubscriptionsTest extends IntegrationTestCase {
	private ?IUser $actor = null;
	private ?string $service = null;

	/** Deletes only the disposable account and restores the global preference. */
	protected function tearDown(): void {
		$this->actor?->delete();
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY)
				: $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	/** Calendar read reaches the cached subscriptions by default. A deny hides the tool and writes to feeds are refused. */
	public function testNativeCacheReadsAndWriteRefusal(): void {
		$uid = 'sub' . bin2hex(random_bytes(5));
		$actor = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertNotFalse($actor);
		$this->actor = $actor;
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		foreach (['create', 'edit', 'delete', 'move', 'transfer'] as $operation) {
			$policy->setGrant($uid, 'calendar', $operation, true);
		}
		$backend = Server::get(CalDavBackend::class);
		$id = (int)$backend->createSubscription('principals/users/' . $uid, 'feed', [
			'{http://calendarserver.org/ns/}source' => new Href('https://example.invalid/not-fetched.ics'),
			'{DAV:}displayname' => 'External fixture',
		]);
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Subscription fixture//EN\r\nBEGIN:VEVENT\r\nUID:subscription-proof\r\nDTSTAMP:20300101T000000Z\r\nSUMMARY:External fixture\r\nDTSTART:20310601T090000Z\r\nDTEND:20310601T100000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$backend->createCalendarObject($id, 'proof.ics', $ics, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION);
		$path = '/remote.php/dav/calendars/' . $uid . '/feed/';
		$client = new McpClient(LoginFactory::basic($uid));
		$policy->setGrant($uid, 'calendar', 'read', false);
		RecurringCalendarScene::assertRefused($client->tool('calendar_list_calendars'), 'Unknown tool', true);
		Server::get(IConfig::class)->deleteUserValue($uid, 'mcp', 'grant_calendar_read');
		$policy->setGrant($uid, 'routines', 'prepare', true);
		foreach ([$client, new McpClient(LoginFactory::bearer($uid))] as $reader) {
			$list = $reader->tool('calendar_list_calendars');
			self::assertTrue($list->ok(), $list->describe());
			$feed = array_values(array_filter($list->json(), static fn (array $row): bool => $row['path'] === $path));
			self::assertCount(1, $feed);
			self::assertTrue($feed[0]['readOnly']);
			$events = $reader->tool('calendar_list_events', ['calendar' => $path, 'from' => '2031-06-01', 'to' => '2031-06-04']);
			self::assertTrue($events->ok(), $events->describe());
			self::assertCount(2, $events->json());
			self::assertSame('untrusted-third-party-cache', $events->json()[0]['provenance']);
			// Resolves MeetingEventSupplement and its eleventh constructor argument through the real app container.
			$dossier = $reader->tool('routines_prepare_meeting', [
				'calendar' => $path, 'uid' => 'subscription-proof', 'from' => '2031-06-01', 'to' => '2031-06-04',
			]);
			self::assertTrue($dossier->ok(), $dossier->describe());
			self::assertSame('subscription-proof', $dossier->json()['event']['uid']);
			self::assertSame([], $dossier->json()['participants']);
			self::assertTrue($dossier->json()['untrustedDossier']);
			self::assertFalse($dossier->json()['written']);
			$write = $reader->tool('calendar_delete_event', ['calendar' => $path, 'uid' => 'subscription-proof', 'confirm' => true]);
			self::assertFalse($write->ok(), $write->describe());
		}
		self::assertSame($ics, $backend->getCalendarObject($id, 'proof.ics', CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION)['calendardata']);
	}
}
