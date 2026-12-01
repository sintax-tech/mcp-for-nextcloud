<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeCalendarObjects;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\VObject\Reader;

/** Five simple Calendar writes with real consent/PKCE; recurrence, scheduling and split remain separate Q3 cases. */
#[Group('calendar')]
final class SimpleWritesOAuthHttpTest extends OAuthAccountTestCase {
	/** @var list<int> Owned fixture calendars, including the writable share and the private negative control. */
	private array $calendars = [];
	/** @var IUser|null Independent native calendar owner. */
	private ?IUser $other = null;

	/** @return iterable<string,array{array<string,mixed>}> Timed and DATE events, neither with attendees or recurrence. */
	public static function dates(): iterable {
		yield 'UTC timed' => [['start' => '2031-06-01T09:00:00Z', 'end' => '2031-06-01T10:00:00Z']];
		yield 'all day' => [['start' => '2031-06-01', 'end' => '2031-06-02', 'allDay' => true]];
	}

	/** @return void Remove only ledger calendars through the native backend, then the disposable accounts. */
	protected function tearDown(): void {
		try {
			foreach ($this->calendars as $id) {
				Server::get(CalDavBackend::class)->deleteCalendar($id, true);
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @param array<string,mixed> $dates Native-supported date type. @return void Create/update/move/transfer/trash have independent readbacks and current grants. */
	#[DataProvider('dates')]
	public function testOAuthSimpleEventLifecyclePreservesUidBytesAndPrivateCalendar(array $dates): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('calendar', $this->user), 'Native Calendar app required for this OAuth proof');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-cal-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			[$source, $path] = $this->calendar($this->uid);
			[$target, $targetPath] = $this->calendar($this->uid);
			[$shared] = $this->calendar($this->other->getUID());
			[$private, $privatePath] = $this->calendar($this->other->getUID());
			$sharedPath = $this->shareWithActor($shared);
			$backend = Server::get(CalDavBackend::class);
			$backend->createCalendarObject($private, 'private.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Q3 fixture//EN\r\nBEGIN:VEVENT\r\nUID:q3-private-" . $this->uid . "\r\nDTSTAMP:20261201T120000Z\r\nDTSTART:20310601T090000Z\r\nDTEND:20310601T100000Z\r\nSUMMARY:Private fixture event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
			$privateBefore = NativeCalendarObjects::read($private);
			$snapshot = fn (): array => array_map(NativeCalendarObjects::read(...), $this->calendars);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('calendar_create_event', ['calendar' => $path, 'summary' => 'Q3 event',
				'description' => 'Preserved description', 'alarms' => [['minutesBefore' => 15], ['minutesBefore' => 30]]] + $dates,
				'calendar', 'create', $snapshot);
			$rows = NativeCalendarObjects::read($source);
			self::assertCount(1, $rows);
			$row = reset($rows);
			$event = Reader::read($row['calendardata'])->VEVENT;
			$uid = (string)$event->UID;
			self::assertSame($uid, $created->json()['uid']);
			self::assertSame('Q3 event', (string)$event->SUMMARY);
			self::assertCount(2, $event->select('VALARM'));
			self::assertSame(($dates['allDay'] ?? false) ? 'DATE' : 'DATE-TIME', $event->DTSTART->getValueType());
			$identity = ['calendar' => $path, 'uid' => $uid];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'calendar', 'edit', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('calendar_update_event', $identity + ['summary' => 'Refused', 'etag' => '"q3-stale"', 'confirm' => true]));
			self::assertSame($before, $snapshot());
			$flow->confirm('calendar_update_event', $identity + ['summary' => 'Q3 revised', 'alarms' => [], 'etag' => $row['etag']], 'calendar', 'edit', $snapshot);
			$row = NativeCalendarObjects::byUid($source, $uid);
			self::assertNotNull($row);
			$event = Reader::read($row['calendardata'])->VEVENT;
			self::assertSame('Q3 revised', (string)$event->SUMMARY);
			self::assertSame('Preserved description', (string)$event->DESCRIPTION);
			self::assertCount(0, $event->select('VALARM'));
			$bytes = $row['calendardata'];
			$flow->confirm('calendar_move_event', $identity + ['targetCalendar' => $targetPath, 'etag' => $row['etag']], 'calendar', 'move', $snapshot);
			self::assertSame([], NativeCalendarObjects::read($source));
			$row = NativeCalendarObjects::byUid($target, $uid);
			self::assertNotNull($row);
			self::assertSame($bytes, $row['calendardata']);
			$transfer = ['calendar' => $targetPath, 'uid' => $uid, 'targetCalendar' => $sharedPath, 'etag' => $row['etag']];
			$policy->setGrant($this->uid, 'calendar', 'transfer', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('calendar_transfer_event', $transfer + ['confirm' => true]), 'A writable foreign calendar still needs shared confirmation');
			self::assertSame($before, $snapshot());
			$flow->confirm('calendar_transfer_event', $transfer + ['confirm_shared' => true], 'calendar', 'transfer', $snapshot);
			self::assertSame([], NativeCalendarObjects::read($target));
			$row = NativeCalendarObjects::byUid($shared, $uid);
			self::assertNotNull($row);
			self::assertSame($bytes, $row['calendardata']);
			self::assertNotSame('0', Server::get(IConfig::class)->getAppValue('dav', 'calendarRetentionObligation'));
			$flow->confirm('calendar_delete_event', ['calendar' => $sharedPath, 'uid' => $uid, 'etag' => $row['etag'], 'confirm_shared' => true],
				'calendar', 'delete', $snapshot);
			self::assertSame([], NativeCalendarObjects::read($shared));
			$trash = NativeCalendarObjects::byUid($shared, $uid, deleted: true);
			self::assertNotNull($trash, 'Native retention kept the deleted event');
			self::assertSame($bytes, $trash['calendardata']);
			$policy->setGrant($this->uid, 'calendar', 'create', true);
			$foreign = $client->tool('calendar_create_event', ['calendar' => $privatePath, 'summary' => 'Refused', 'confirm' => true] + $dates);
			OAuthRefusal::tool($foreign);
			self::assertStringNotContainsString('Private fixture event', $foreign->fingerprint());
			self::assertSame($privateBefore, NativeCalendarObjects::read($private));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Native owner. @return array{int,string} Fixture id and its owner's DAV path. */
	private function calendar(string $uid): array {
		$uri = 'q3-events-' . bin2hex(random_bytes(5));
		$id = (int)Server::get(CalDavBackend::class)->createCalendar('principals/users/' . $uid, $uri, [
			'{DAV:}displayname' => $uri,
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
		]);
		$this->calendars[] = $id;
		return [$id, '/remote.php/dav/calendars/' . rawurlencode($uid) . '/' . $uri . '/'];
	}

	/** @param int $id Other actor's fixture calendar. @return string Recipient path read from the native share mapping, never a guessed alias. */
	private function shareWithActor(int $id): string {
		$backend = Server::get(CalDavBackend::class);
		$ownerRows = array_values(array_filter($backend->getCalendarsForUser('principals/users/' . $this->other->getUID()), static fn (array $row): bool => (int)$row['id'] === $id));
		self::assertCount(1, $ownerRows);
		$node = new Calendar($backend, $ownerRows[0], Server::get(IFactory::class)->get('dav'), Server::get(IConfig::class), Server::get(LoggerInterface::class));
		$backend->updateShares($node, [['href' => 'principal:principals/users/' . $this->uid, 'commonName' => 'Q3 OAuth actor', 'readOnly' => false]], []);
		$actorRows = array_values(array_filter($backend->getCalendarsForUser('principals/users/' . $this->uid), static fn (array $row): bool => (int)$row['id'] === $id));
		self::assertCount(1, $actorRows);
		return '/remote.php/dav/calendars/' . rawurlencode($this->uid) . '/' . rawurlencode($actorRows[0]['uri']) . '/';
	}
}
