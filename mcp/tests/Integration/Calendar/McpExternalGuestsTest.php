<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OC\SystemConfig;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Mail\MailSinkSessions;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory};
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

/** Actual native iMIP through the same loopback SMTP collector used by the Mail integration cells. */
final class McpExternalGuestsTest extends IntegrationTestCase {
	use MailSinkSessions;

	/** @var array<string,array{had:bool,value:mixed}> Only SMTP settings changed for this disposable instance. */
	private array $smtp = [];
	/** @var array<string,bool> Restored actor grants. */
	private array $grants = [];
	/** @var array<string,?string> Original MCP service and actor switches. */
	private array $policyBefore = [];
	/** Whether the native setting had a stored value. */
	private bool $imipHad = false;
	/** Original organizer address in the disposable fixture. */
	private ?string $organizerEmail = null;
	/** Whether the organizer address was changed. */
	private bool $organizerChanged = false;
	/** Calendar created by this test. */
	private ?int $calendar = null;
	/** Restored native invitation setting. */
	private mixed $imip = null;
	/** Native setting storage type. */
	private ?int $imipType = null;

	/** @return void Route native mail to the existing loopback collector and grant this actor explicitly. */
	protected function setUp(): void {
		parent::setUp();
		self::assertSame('1', getenv('MCP_IT_WITH_MAIL'), 'This focal test requires the standard Mail collector provisioned by the official harness');
		$config = Server::get(IConfig::class);
		$keys = Server::get(SystemConfig::class)->getKeys();
		$settings = ['mail_smtpmode'=>'smtp','mail_smtphost'=>'127.0.0.1','mail_smtpport'=>2525,'mail_smtpsecure'=>'',
			'mail_smtpauth'=>false,'mail_from_address'=>'eg66','mail_domain'=>'example.net'];
		foreach ($settings as $key => $value) {
			$this->smtp[$key] = ['had'=>in_array($key, $keys, true),'value'=>$config->getSystemValue($key)];
		}
		$config->setSystemValues($settings);
		$apps = Server::get(IAppConfig::class);
		$this->imipHad = $apps->hasKey('dav', 'sendInvitations');
		try { $this->imipType = $apps->getValueType('dav', 'sendInvitations', null); }
		catch (\OCP\Exceptions\AppConfigUnknownKeyException) { $this->imipType = null; }
		$this->imip = ($this->imipType & IAppConfig::VALUE_BOOL) !== 0 ? $apps->getValueBool('dav', 'sendInvitations', true) : $apps->getValueString('dav', 'sendInvitations', 'yes');
		$this->setImip(true);
		$organizer = Server::get(IUserManager::class)->get(Fixtures::ALICE);
		self::assertNotNull($organizer);
		$this->organizerEmail = $organizer->getEMailAddress();
		$this->organizerChanged = true;
		$organizer->setEMailAddress('eg66-organizer@example.net');
		$policy = Server::get(GrantPolicy::class);
		$users = Server::get(IUserConfig::class);
		$this->policyBefore = [
			'service'=>$apps->hasKey('mcp', GrantPolicy::SERVICE_KEY) ? $apps->getValueString('mcp', GrantPolicy::SERVICE_KEY) : null,
			'eligible'=>$users->hasKey(Fixtures::ALICE,'mcp',GrantPolicy::ELIGIBLE_KEY) ? $users->getValueString(Fixtures::ALICE,'mcp',GrantPolicy::ELIGIBLE_KEY) : null,
			'connected'=>$users->hasKey(Fixtures::ALICE,'mcp',GrantPolicy::CONNECTED_KEY) ? $users->getValueString(Fixtures::ALICE,'mcp',GrantPolicy::CONNECTED_KEY) : null,
		];
		$policy->setGlobalEnabled(true);
		$policy->setEligible(Fixtures::ALICE, true);
		$policy->setConnected(Fixtures::ALICE, true);
		foreach (['create','edit','external_guests'] as $operation) {
			$this->grants[$operation] = $policy->granted(Fixtures::ALICE, 'calendar', $operation);
			$policy->setGrant(Fixtures::ALICE, 'calendar', $operation, true);
		}
	}

	/** @return void Restore only touched configuration and dispose of this test calendar. */
	protected function tearDown(): void {
		try {
			if ($this->calendar !== null) { Server::get(CalDavBackend::class)->deleteCalendar($this->calendar, true); }
			if ($this->organizerChanged) {
				Server::get(IUserManager::class)->get(Fixtures::ALICE)?->setEMailAddress($this->organizerEmail ?? '');
			}
			$policy = Server::get(GrantPolicy::class);
			foreach ($this->grants as $operation => $allow) { $policy->setGrant(Fixtures::ALICE, 'calendar', $operation, $allow); }
			$apps = Server::get(IAppConfig::class);
			if (!$this->imipHad) {
				$apps->deleteKey('dav','sendInvitations');
			} elseif ($this->imipType !== null && ($this->imipType & IAppConfig::VALUE_BOOL) !== 0) {
				$apps->setValueBool('dav','sendInvitations',(bool)$this->imip);
			} elseif ($this->imip !== null) {
				$apps->setValueString('dav','sendInvitations',(string)$this->imip);
			}
			$config = Server::get(IConfig::class);
			if ($this->policyBefore !== []) {
				$this->policyBefore['service'] === null ? $config->deleteAppValue('mcp',GrantPolicy::SERVICE_KEY) : $config->setAppValue('mcp',GrantPolicy::SERVICE_KEY,$this->policyBefore['service']);
				foreach (['eligible'=>GrantPolicy::ELIGIBLE_KEY,'connected'=>GrantPolicy::CONNECTED_KEY] as $key=>$setting) {
					$this->policyBefore[$key] === null ? $config->deleteUserValue(Fixtures::ALICE,'mcp',$setting) : $config->setUserValue(Fixtures::ALICE,'mcp',$setting,$this->policyBefore[$key]);
				}
			}
			foreach ($this->smtp as $key => $state) {
				$state['had'] ? $config->setSystemValue($key, $state['value']) : $config->deleteSystemValue($key);
			}
		} finally { parent::tearDown(); }
	}

	/** @return void Preview, suppression and grant refusal send nothing; one confirmed native invitation sends one iMIP message. */
	public function testNativeExternalInvitationSendsExactlyOnce(): void {
		$uri = 'mcp-it-eg66-' . bin2hex(random_bytes(4));
		$this->calendar = (int)Server::get(CalDavBackend::class)->createCalendar('principals/users/' . Fixtures::ALICE, $uri, [
			'{DAV:}displayname'=>$uri,
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'=>new SupportedCalendarComponentSet(['VEVENT']),
		]);
		$path = '/remote.php/dav/calendars/' . Fixtures::ALICE . '/' . $uri . '/';
		$start = new \DateTimeImmutable('+7 days', new \DateTimeZone('UTC'));
		$args = ['calendar'=>$path,'summary'=>'External invitation','start'=>$start->format(DATE_ATOM),'end'=>$start->modify('+1 hour')->format(DATE_ATOM),
			'external_guests'=>['eg66-recipient@example.net']];
		$client = new McpClient(LoginFactory::basic(Fixtures::ALICE));
		$initial = count($this->sinkSessions());
		$preview = $client->tool('calendar_create_event', $args + ['send_invitations'=>true]);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertSame($initial, count($this->sinkSessions()));
		$this->setImip(false);
		$refused = $client->write('calendar_create_event', $args + ['send_invitations'=>true]);
		self::assertFalse($refused->ok(), $refused->describe());
		$suppressed = $client->write('calendar_create_event', $args + ['send_invitations'=>false]);
		self::assertTrue($suppressed->ok(), $suppressed->describe());
		self::assertSame('external', $suppressed->json()['scheduling']['guestDisclosure']['participants'][0]['kind']);
		self::assertSame($initial, count($this->sinkSessions()));
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(Fixtures::ALICE,'calendar','external_guests',false);
		$denied = $client->write('calendar_create_event', $args);
		self::assertFalse($denied->ok(), $denied->describe());
		self::assertSame($initial, count($this->sinkSessions()));
		$policy->setGrant(Fixtures::ALICE,'calendar','external_guests',true);
		$this->setImip(true);
		$sent = $client->write('calendar_create_event', $args + ['send_invitations'=>true]);
		self::assertTrue($sent->ok(), $sent->describe());
		$sessions = $this->newSinkSessions($initial, 1);
		self::assertCount(1, $sessions);
		self::assertSame(['eg66-recipient@example.net'], array_column($sessions[0]['rcpt'],'address'));
		self::assertTrue($sessions[0]['answered']);
		self::assertTrue(stripos((string)$sessions[0]['message'], 'Content-Type: text/calendar; method=REQUEST') !== false, 'The SMTP message must contain the native iMIP REQUEST calendar MIME part');
		self::assertFalse($sent->json()['scheduling']['guestDisclosure']['notificationDeliveryVerified']);
	}

	/** @return void Native occurrence edits preserve organizer parameters, and partial guest updates refuse even with hidden UID guests. */
	public function testOccurrenceOrganizerAndHiddenUidUpdate(): void {
		$backend = Server::get(CalDavBackend::class);
		$uri = 'mcp-it-eg66-occurrence-' . bin2hex(random_bytes(4));
		$this->calendar = (int)$backend->createCalendar('principals/users/' . Fixtures::ALICE, $uri, [
			'{DAV:}displayname'=>$uri, '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'=>new SupportedCalendarComponentSet(['VEVENT']),
		]);
		$path = '/remote.php/dav/calendars/' . Fixtures::ALICE . '/' . $uri . '/';
		$credential = LoginFactory::basic(Fixtures::ALICE);
		$client = new McpClient($credential);
		$uid = 'eg66-custom-organizer';
		$organizer = 'ORGANIZER;CN=Custom Organizer;SCHEDULE-AGENT=SERVER:mailto:EG66-ORGANIZER@example.net';
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:eg66\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20261201T000000Z\r\nDTSTART:20261209T120000Z\r\nDTEND:20261209T130000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Custom\r\n$organizer\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$backend->createCalendarObject($this->calendar, 'custom.ics', $ics);
		$updated = $client->write('calendar_update_event', ['calendar'=>$path,'uid'=>$uid,'recurrenceId'=>'2026-12-10T12:00:00Z',
			'attendees'=>[], 'external_guests'=>['eg66-occurrence@example.net'],'send_invitations'=>false]);
		self::assertTrue($updated->ok(), $updated->describe());
		$events = \Sabre\VObject\Reader::read($this->readDav($path . 'custom.ics', $credential))->select('VEVENT');
		self::assertCount(2, $events);
		$expected = \Sabre\VObject\Reader::read($ics)->VEVENT->ORGANIZER->serialize();
		foreach ($events as $event) { self::assertSame($expected, $event->ORGANIZER->serialize()); }

		$unorganized = 'eg66-no-organizer';
		$backend->createCalendarObject($this->calendar, 'unorganized.ics', str_replace(
			[$uid, $organizer . "\r\n"], [$unorganized, ''], $ics,
		));
		$firstGuest = $client->write('calendar_update_event', [
			'calendar' => $path, 'uid' => $unorganized, 'recurrenceId' => '2026-12-10T12:00:00Z',
			'attendees' => [], 'external_guests' => ['eg66-first-occurrence@example.net'], 'send_invitations' => false,
		]);
		self::assertTrue($firstGuest->ok(), $firstGuest->describe());
		$components = array_values(\Sabre\VObject\Reader::read($this->readDav($path . 'unorganized.ics', $credential))->select('VEVENT'));
		self::assertCount(2, $components);
		self::assertFalse(isset($components[0]->ORGANIZER));
		self::assertSame('mailto:eg66-organizer@example.net', (string)$components[1]->ORGANIZER);
		self::assertSame('mailto:eg66-first-occurrence@example.net', (string)$components[1]->ATTENDEE);

		$people = Server::get(IUserManager::class);
		$bob = $people->get(Fixtures::BOB);
		self::assertNotNull($bob);
		$email = $bob->getEMailAddress();
		$groups = Server::get(\OCP\IGroupManager::class)->getUserGroups($bob);
		$config = Server::get(IConfig::class);
		$priorHad = in_array('shareapi_only_share_with_group_members', $config->getAppKeys('core'), true);
		$prior = $config->getAppValue('core','shareapi_only_share_with_group_members','no');
		try {
			$bob->setEMailAddress('eg66-hidden-account@example.net');
			foreach ($groups as $group) { $group->removeUser($bob); }
			$config->setAppValue('core','shareapi_only_share_with_group_members','yes');
			$foreignUid = 'eg66-foreign-organizer';
			$foreignOrganizer = 'ORGANIZER;CN=Imported Organizer:mailto:eg66-former@example.net';
			$backend->createCalendarObject($this->calendar, 'foreign.ics', str_replace(
				[$uid, $organizer], [$foreignUid, $foreignOrganizer], $ics,
			));
			$foreignTarget = ['calendar' => $path, 'uid' => $foreignUid, 'recurrenceId' => '2026-12-10T12:00:00Z'];
			$original = $this->readDav($path . 'foreign.ics', $credential);
			$previousSessions = count($this->sinkSessions());
			$external = $client->write('calendar_update_event', $foreignTarget + [
				'attendees' => [], 'external_guests' => ['eg66-foreign-external@example.net'], 'send_invitations' => true,
			]);
			self::assertFalse($external->ok(), $external->describe());
			self::assertSame($original, $this->readDav($path . 'foreign.ics', $credential));
			self::assertSame($previousSessions, count($this->sinkSessions()));
			$internal = $client->write('calendar_update_event', $foreignTarget + [
				'attendees' => [Fixtures::BOB], 'send_invitations' => false,
			]);
			self::assertTrue($internal->ok(), $internal->describe());
			$foreign = array_values(\Sabre\VObject\Reader::read($this->readDav($path . 'foreign.ics', $credential))->select('VEVENT'));
			self::assertCount(2, $foreign);
			self::assertSame('mailto:eg66-former@example.net', (string)$foreign[1]->ORGANIZER);
			self::assertSame('mailto:eg66-hidden-account@example.net', (string)$foreign[1]->ATTENDEE);

			$created = $client->write('calendar_create_event', ['calendar'=>$path,'summary'=>'Hidden UID guest','start'=>'2026-12-09T15:00:00Z','end'=>'2026-12-09T16:00:00Z','attendees'=>[Fixtures::BOB],'send_invitations'=>false]);
			self::assertTrue($created->ok(), $created->describe());
			$target = $created->json()['uid'];
			$before = $this->readDav($path . $target . '.ics', $credential);
			$refused = $client->write('calendar_update_event', ['calendar'=>$path,'uid'=>$target,'external_guests'=>['other@example.net'],'send_invitations'=>false]);
			self::assertSame(-32602, $refused->body['error']['code'] ?? null, $refused->describe());
			self::assertSame($before, $this->readDav($path . $target . '.ics', $credential));
		} finally {
			$bob->setEMailAddress($email ?? '');
			foreach ($groups as $group) { $group->addUser($bob); }
			if ($priorHad) { $config->setAppValue('core','shareapi_only_share_with_group_members',$prior); }
			else { $config->deleteAppValue('core','shareapi_only_share_with_group_members'); }
		}
	}

	/** @return void The first invitation on an uninvited imported series is sent by its new organizer. */
	public function testFirstSeriesInvitationUsesTheActingOrganizer(): void {
		$backend = Server::get(CalDavBackend::class);
		$uri = 'mcp-it-eg66-first-invite-' . bin2hex(random_bytes(4));
		$this->calendar = (int)$backend->createCalendar('principals/users/' . Fixtures::ALICE, $uri, [
			'{DAV:}displayname' => $uri,
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
		]);
		$uid = 'eg66-first-series-invitation';
		$previous = 'ORGANIZER;CN=Former Organizer:mailto:eg66-former@example.net';
		// Native iMIP suppresses invitations after the last occurrence.
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$start = $now->modify('+7 days')->setTime(12, 0);
		$stamp = $now->format('Ymd\THis\Z');
		$first = $start->format('Ymd\THis\Z');
		$firstEnd = $start->modify('+1 hour')->format('Ymd\THis\Z');
		$occurrence = $start->modify('+1 day')->format('Ymd\THis\Z');
		$moved = $start->modify('+1 day +2 hours')->format('Ymd\THis\Z');
		$movedEnd = $start->modify('+1 day +3 hours')->format('Ymd\THis\Z');
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:eg66\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:$stamp\r\nDTSTART:$first\r\nDTEND:$firstEnd\r\nRRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Imported series\r\n$previous\r\nEND:VEVENT\r\n"
			. "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:$stamp\r\nRECURRENCE-ID:$occurrence\r\nDTSTART:$moved\r\nDTEND:$movedEnd\r\nSUMMARY:Moved instance\r\n$previous\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$backend->createCalendarObject($this->calendar, 'first-invite.ics', $ics);
		$this->setImip(true);
		$initial = count($this->sinkSessions());
		$credential = LoginFactory::basic(Fixtures::ALICE);
		$client = new McpClient($credential);
		$path = '/remote.php/dav/calendars/' . Fixtures::ALICE . '/' . $uri . '/';
		$started = microtime(true);
		$reply = $client->write('calendar_update_event', [
			'calendar' => $path,
			'uid' => $uid,
			'attendees' => [],
			'external_guests' => ['eg66-first-series@example.net'],
			'send_invitations' => true,
		]);
		self::assertTrue($reply->ok(), $reply->describe());
		$written = \Sabre\VObject\Reader::read($this->readDav($path . 'first-invite.ics', $credential))->select('VEVENT');
		self::assertCount(2, $written);
		foreach ($written as $component) {
			self::assertSame('mailto:eg66-organizer@example.net', (string)$component->ORGANIZER);
		}
		$sessions = $this->newSinkSessions($initial, 1, $started);
		self::assertCount(1, $sessions);
		self::assertSame(['eg66-first-series@example.net'], array_column($sessions[0]['rcpt'], 'address'));
		self::assertTrue($sessions[0]['answered']);
		self::assertStringContainsString('Content-Type: text/calendar; method=REQUEST', (string)$sessions[0]['message']);
	}

	/** @param string $path Object DAV path. @param Credential $credential Acting calendar account. @return string Fresh native object from an independent HTTP request. */
	private function readDav(string $path, Credential $credential): string {
		$response = Http::request('GET', Http::BASE . $path, ['Authorization: ' . $credential->authorization()]);
		self::assertSame(200, $response['status']);
		return $response['body'];
	}

	/** @param bool $enabled Requested native iMIP configuration. @return void Set the native setting using its declared runtime type. */
	private function setImip(bool $enabled): void {
		$apps = Server::get(IAppConfig::class);
		if ($this->imipType !== null && ($this->imipType & IAppConfig::VALUE_BOOL) !== 0) {
			$apps->setValueBool('dav','sendInvitations',$enabled);
		} else { $apps->setValueString('dav','sendInvitations',$enabled ? 'yes' : 'no'); }
	}
}
