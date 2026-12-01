<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\DAV\BackgroundJob\OutOfOfficeEventDispatcherJob;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Service\AbsenceService;
use OCP\BackgroundJob\IJobList;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use PHPUnit\Framework\Assert;
use Sabre\VObject\Reader;

/** Disposable organizer and distinct calendar owner, all setup and reads through native HTTP. */
final class FreeBusyScene {
	/** Authenticated organizer. */
	public readonly IUser $actor;
	/** Participant whose published property and private events are checked. */
	public readonly IUser $owner;
	/** Original installation switch. */
	private string $service;

	/** Create only owned accounts and opt in the organizer's existing grant. */
	public function __construct() {
		$this->actor = $this->account();
		$this->owner = $this->account();
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($this->actor->getUID(), true);
		$policy->setConnected($this->actor->getUID(), true);
		$policy->setGrant($this->actor->getUID(), 'calendar', 'availability', true);
	}

	/** @return void remove only owned accounts and restore global switch */
	public function close(): void {
		$absence = Server::get(AbsenceService::class)->getAbsence($this->owner->getUID());
		if ($absence !== null) {
			foreach (['start', 'end'] as $event) Server::get(IJobList::class)->remove(OutOfOfficeEventDispatcherJob::class, ['id' => $absence->getId(), 'event' => $event]);
			Server::get(AbsenceMapper::class)->deleteByUserId($this->owner->getUID());
		}
		$this->actor->delete(); $this->owner->delete();
		$config = Server::get(IConfig::class);
		$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY) : $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
	}

	/** @return void create the owner's future absence through the native service and its calendar listener */
	public function absence(): void {
		Server::get(AbsenceService::class)->createOrUpdateAbsence($this->owner, '2027-03-15', '2027-03-16', 'Away', 'Private absence message', null, null);
	}

	/** @param string $ics native availability document @return void */
	public function hours(string $ics): void {
		$body = '<d:propertyupdate xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop><c:calendar-availability>'
			. htmlspecialchars($ics, ENT_XML1) . '</c:calendar-availability></d:prop></d:set></d:propertyupdate>';
		$result = $this->request($this->owner, 'PROPPATCH', 'inbox/', ['Content-Type: application/xml'], $body);
		Assert::assertSame(207, $result['status'], $result['body']);
		Assert::assertStringContainsString('200 OK', $result['body']);
	}

	/** @param string $properties event status/transparency @return string original event bytes */
	public function event(string $properties): string {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Native rules//EN\r\nBEGIN:VEVENT\r\nUID:mcp-native-rule\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270315T140000Z\r\nDTEND:20270315T150000Z\r\nSUMMARY:Hidden participant title\r\nCLASS:PRIVATE\r\n$properties" . "END:VEVENT\r\nEND:VCALENDAR\r\n";
		$put = $this->request($this->owner, 'PUT', 'personal/mcp-native-rule.ics', ['Content-Type: text/calendar'], $ics);
		Assert::assertContains($put['status'], [201, 204], $put['body']);
		return $this->eventBytes();
	}

	/** @return string readback of the owner's disposable event */
	public function eventBytes(): string {
		$result = $this->request($this->owner, 'GET', 'personal/mcp-native-rule.ics');
		Assert::assertSame(200, $result['status']);
		return $result['body'];
	}

	/**
	 * @param string $start exact timestamp including offset
	 * @param string $end exact timestamp including offset
	 * @param bool $free expected native availability
	 * @return void compare full DAV and MCP, preserving inbox state and omitting every event detail
	 */
	public function compare(string $start, string $end, bool $free): void {
		$before = $this->inbox();
		$utc = new DateTimeZone('UTC');
		$from = (new DateTimeImmutable($start))->setTimezone($utc);
		$to = (new DateTimeImmutable($end))->setTimezone($utc);
		$email = $this->owner->getEMailAddress(); $organizer = $this->actor->getEMailAddress();
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Native rules//EN\r\nMETHOD:REQUEST\r\nBEGIN:VFREEBUSY\r\nUID:mcp-native-query\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:" . $from->format('Ymd\THis\Z') . "\r\nDTEND:" . $to->format('Ymd\THis\Z') . "\r\nORGANIZER:mailto:$organizer\r\nATTENDEE:mailto:$email\r\nEND:VFREEBUSY\r\nEND:VCALENDAR\r\n";
		$native = $this->request($this->actor, 'POST', 'outbox/', ['Content-Type: text/calendar'], $ics);
		Assert::assertSame(200, $native['status'], $native['body']);
		$xml = new \SimpleXMLElement($native['body']);
		$data = $xml->xpath('//*[local-name()="calendar-data"]');
		Assert::assertCount(1, $data);
		$calendar = Reader::read((string)$data[0]);
		Assert::assertSame($free, $calendar->VFREEBUSY->isFree($from, $to), 'Native reference verdict');
		$calendar->destroy();
		$reply = (new McpClient(LoginFactory::basic($this->actor->getUID())))->tool('calendar_check_availability', [
			'participants' => [$this->owner->getUID(), 'outside@example.invalid'], 'start' => $start, 'end' => $end, 'timezone' => 'America/New_York',
		]);
		Assert::assertTrue($reply->ok(), $reply->describe());
		Assert::assertSame($free ? 'free' : 'busy', $reply->json()['participants'][0]['status']);
		Assert::assertSame('unknown', $reply->json()['participants'][1]['status']);
		Assert::assertFalse($reply->json()['complete']);
		Assert::assertStringNotContainsString('Hidden participant title', $reply->fingerprint());
		Assert::assertSame($before, $this->inbox(), 'Free/busy generates no scheduling objects');
	}

	/** @return string owner-authorized inbox projection before/after scheduling reads */
	private function inbox(): string {
		$result = $this->request($this->owner, 'PROPFIND', 'inbox/', ['Depth: 1', 'Content-Type: application/xml'], '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>');
		Assert::assertSame(207, $result['status']);
		return $result['body'];
	}

	/** @return IUser owned local account with native first-login provisioning */
	private function account(): IUser {
		$uid = 'mcp-it-rules-' . bin2hex(random_bytes(4));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		Assert::assertInstanceOf(IUser::class, $user);
		$user->setSystemEMailAddress($uid . '@example.invalid');
		Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($user));
		return $user;
	}

	/** @param IUser $actor HTTP identity @param string $method native DAV method @param string $path relative calendar path @param list<string> $headers request headers @param string|null $body request document @return array{status:int,headers:string,body:string} */
	private function request(IUser $actor, string $method, string $path, array $headers = [], ?string $body = null): array {
		return Http::request($method, Http::BASE . '/remote.php/dav/calendars/' . rawurlencode($actor->getUID()) . '/' . $path,
			['Authorization: ' . LoginFactory::basic($actor->getUID())->authorization(), ...$headers], $body);
	}
}
