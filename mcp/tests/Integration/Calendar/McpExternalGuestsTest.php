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
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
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
		$args = ['calendar'=>$path,'summary'=>'External invitation','start'=>'2026-12-09T12:00:00Z','end'=>'2026-12-09T13:00:00Z',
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

	/** @param bool $enabled Requested native iMIP configuration. @return void Set the native setting using its declared runtime type. */
	private function setImip(bool $enabled): void {
		$apps = Server::get(IAppConfig::class);
		if ($this->imipType !== null && ($this->imipType & IAppConfig::VALUE_BOOL) !== 0) {
			$apps->setValueBool('dav','sendInvitations',$enabled);
		} else { $apps->setValueString('dav','sendInvitations',$enabled ? 'yes' : 'no'); }
	}
}
