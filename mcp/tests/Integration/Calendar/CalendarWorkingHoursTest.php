<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use Sabre\VObject\Reader;
use PHPUnit\Framework\Attributes\DataProvider;

/** Compares native DAV and MCP with the same owner's availability, principal and ACL on NC34/35. */
final class CalendarWorkingHoursTest extends IntegrationTestCase {
	/** @var list<IUser> disposable accounts, deleted even when the regression assertion fails */
	private array $actors = [];
	/** Original installation switch, restored after each test. */
	private ?string $service = null;

	/** @return void restore the shared switch and remove only the account created here */
	protected function tearDown(): void {
		foreach ($this->actors as $actor) $actor->delete();
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY)
				: $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	/** @return iterable<string,array{bool}> native owner and published cross-user properties */
	public static function audiences(): iterable {
		yield 'owner' => [false];
		yield 'different organizer' => [true];
	}

	/** @param bool $crossUser whether organizer and owner differ @return void */
	#[DataProvider('audiences')]
	public function testStoredWorkingHoursAreRespectedByMcp(bool $crossUser): void {
		$uid = 'mcp-it-hours-' . bin2hex(random_bytes(4));
		$actor = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $actor);
		$this->actors[] = $actor;
		$email = $uid . '@example.invalid';
		$actor->setSystemEMailAddress($email);
		Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($actor));
		$owner = $actor;
		if ($crossUser) {
			$ownerId = 'mcp-it-hours-' . bin2hex(random_bytes(4));
			$owner = Server::get(IUserManager::class)->createUser($ownerId, bin2hex(random_bytes(24)));
			self::assertInstanceOf(IUser::class, $owner);
			$this->actors[] = $owner;
			$owner->setSystemEMailAddress($ownerId . '@example.invalid');
			Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($owner));
		}
		$targetEmail = $owner->getEMailAddress();
		$ownerHeaders = ['Authorization: ' . LoginFactory::basic($owner->getUID())->authorization()];
		$ownerHome = '/remote.php/dav/calendars/' . rawurlencode($owner->getUID()) . '/';
		$headers = ['Authorization: ' . LoginFactory::basic($uid)->authorization()];
		$home = '/remote.php/dav/calendars/' . rawurlencode($uid) . '/';
		$start = new DateTimeImmutable('2027-06-01T18:00:00Z');
		$end = new DateTimeImmutable('2027-06-01T19:00:00Z');
		$request = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Working hours proof//EN\r\nMETHOD:REQUEST\r\nBEGIN:VFREEBUSY\r\nUID:mcp-hours-query\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270601T180000Z\r\nDTEND:20270601T190000Z\r\nORGANIZER:mailto:$email\r\nATTENDEE:mailto:$targetEmail\r\nEND:VFREEBUSY\r\nEND:VCALENDAR\r\n";
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		$policy->setGrant($uid, 'calendar', 'availability', true);
		$baseline = $this->freeBusy($home, $headers, $request);
		self::assertTrue($baseline->VFREEBUSY->isFree($start, $end), 'Empty calendar is initially free');
		$client = new McpClient(LoginFactory::basic($uid));
		$args = ['participants' => [$owner->getUID()], 'start' => $start->format(DATE_ATOM), 'end' => $end->format(DATE_ATOM), 'timezone' => 'UTC'];
		$withoutHours = $client->tool('calendar_check_availability', $args);
		self::assertTrue($withoutHours->ok(), $withoutHours->describe());
		self::assertSame('free', $withoutHours->json()['participants'][0]['status'], 'A genuinely unset property is not an ACL denial');
		$hours = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Working hours proof//EN\r\nBEGIN:VAVAILABILITY\r\nUID:mcp-work-hours\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270601T000000Z\r\nDTEND:20270602T000000Z\r\nBUSYTYPE:BUSY-UNAVAILABLE\r\nBEGIN:AVAILABLE\r\nUID:mcp-work-day\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270601T090000Z\r\nDTEND:20270601T170000Z\r\nEND:AVAILABLE\r\nEND:VAVAILABILITY\r\nEND:VCALENDAR\r\n";
		$patch = '<d:propertyupdate xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop><c:calendar-availability>'
			. htmlspecialchars($hours, ENT_XML1) . '</c:calendar-availability></d:prop></d:set></d:propertyupdate>';
		$write = Http::request('PROPPATCH', Http::BASE . $ownerHome . 'inbox/', [...$ownerHeaders, 'Content-Type: application/xml'], $patch);
		self::assertSame(207, $write['status'], $write['body']);
		$read = Http::request('PROPFIND', Http::BASE . $ownerHome . 'inbox/', [...$ownerHeaders, 'Depth: 0', 'Content-Type: application/xml'],
			'<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-availability/></d:prop></d:propfind>');
		self::assertSame(207, $read['status'], $read['body']);
		$xml = new \SimpleXMLElement($read['body']);
		$values = $xml->xpath('//*[local-name()="propstat"][contains(*[local-name()="status"], "200") ]/*[local-name()="prop"]/*[local-name()="calendar-availability"]');
		self::assertCount(1, $values);
		self::assertSame(str_replace("\r\n", "\n", $hours), str_replace("\r\n", "\n", (string)$values[0]));
		$native = $this->freeBusy($home, $headers, $request);
		self::assertFalse($native->VFREEBUSY->isFree($start, $end), 'Native DAV applies the stored property with the same principal and ACL');
		self::assertStringContainsString('BUSY-UNAVAILABLE', $native->serialize());
		$reply = $client->tool('calendar_check_availability', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertSame('busy', $reply->json()['participants'][0]['status'], 'MCP must preserve the native BUSY-UNAVAILABLE verdict outside stored working hours');
	}

	/**
	 * @param string $home authenticated owner's calendar home
	 * @param list<string> $headers authentication of that same owner
	 * @param string $request identical VFREEBUSY request before and after setting hours
	 * @return \Sabre\VObject\Component native response, parsed by the pinned native parser
	 */
	private function freeBusy(string $home, array $headers, string $request): \Sabre\VObject\Component {
		$response = Http::request('POST', Http::BASE . $home . 'outbox/', [...$headers, 'Content-Type: text/calendar'], $request);
		self::assertSame(200, $response['status'], $response['body']);
		$xml = new \SimpleXMLElement($response['body']);
		$status = $xml->xpath('//*[local-name()="request-status"]');
		self::assertCount(1, $status);
		self::assertSame('2.0;Success', (string)$status[0]);
		$data = $xml->xpath('//*[local-name()="calendar-data"]');
		self::assertCount(1, $data);
		return Reader::read((string)$data[0]);
	}
}
