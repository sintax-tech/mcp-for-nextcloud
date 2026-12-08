<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient, ToolReply};
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use PHPUnit\Framework\Assert;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Reader;

/** Disposable recurrence actors and authenticated DAV observations; no backend or SQL writes. */
final class RecurringCalendarScene {
	/** @var list<IUser> Accounts owned only by this scene. */
	private array $actors = [];
	/** Previous global service value, restored even after a failed assertion. */
	private string $service;
	/** Actor whose calendar the MCP client changes. */
	public string $owner;
	/** Exclusive empty calendar URI. */
	public string $calendar;
	/** Native app password for independent DAV requests. */
	public Credential $dav;
	/** Bearer client exercises a separate request and fresh admission on every call. */
	public McpClient $client;

	/** Captures global configuration before any setup can fail. */
	public function __construct() {
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
	}

	/** @return void Initializes the owner, grants and a collection without first-login example events. */
	public function open(): void {
		$this->owner = $this->account();
		$this->dav = LoginFactory::basic($this->owner);
		$this->client = new McpClient(LoginFactory::bearer($this->owner));
		$this->createCalendar();
	}

	/** @param string $owner Disposable OAuth account owned by the calling test. @param McpClient $client Already initialized with a token from HTTP consent/PKCE. @return void Create only the independent DAV observation collection; never issue the MCP credential. */
	public function openForOAuthActor(string $owner, McpClient $client): void {
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $owner);
		Assert::assertSame($owner, $client->uid());
		$this->owner = $owner;
		$this->dav = LoginFactory::basic($owner);
		$this->client = $client;
		$this->createCalendar();
	}

	/** @return void Native MKCALENDAR for either caller-owned OAuth actors or the original native recurrence scene. */
	private function createCalendar(): void {
		$this->calendar = '/remote.php/dav/calendars/' . $this->owner . '/recurrence-proof/';
		$reply = $this->request('MKCALENDAR', $this->calendar,
			'<c:mkcalendar xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop>'
			. '<d:displayname>Recurrence proof</d:displayname></d:prop></d:set></c:mkcalendar>', ['Content-Type: application/xml']);
		Assert::assertSame(201, $reply['status']);
	}

	/** @return string New account with first-login DAV collections and explicit MCP grants. */
	public function account(): string {
		$uid = 'mcp-it-rc-' . bin2hex(random_bytes(5));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		Assert::assertNotFalse($user);
		$this->actors[] = $user;
		$user->setSystemEMailAddress($uid . '@example.invalid');
		Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($user));
		$config = Server::get(IConfig::class);
		$config->setUserValue($uid, 'core', 'lang', 'en');
		$config->setUserValue($uid, 'core', 'timezone', 'UTC');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		foreach (['read', 'create', 'edit', 'recurrence'] as $operation) {
			$policy->setGrant($uid, 'calendar', $operation, true);
		}
		return $uid;
	}

	/** @return void Deletes only disposable actors and restores the global switch. */
	public function close(): void {
		try {
			foreach (array_reverse($this->actors) as $actor) { $actor->delete(); }
		} finally {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY)
				: $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
	}

	/**
	 * @param string $method DAV method.
	 * @param string $path Observed collection or object URI.
	 * @param string|null $body Request bytes.
	 * @param list<string> $headers Additional headers, including explicit preconditions.
	 * @param Credential|null $credential Alternate actor; defaults to the owner.
	 * @return array{status:int, headers:string, body:string} Independent HTTP response.
	 */
	public function request(string $method, string $path, ?string $body = null, array $headers = [], ?Credential $credential = null): array {
		return Http::request($method, Http::BASE . $path,
			['Authorization: ' . ($credential ?? $this->dav)->authorization(), ...$headers], $body);
	}

	/**
	 * @param string $uid UID also used as the disposable object's filename.
	 * @return string Known DAV resource URI.
	 */
	public function path(string $uid): string {
		return $this->calendar . rawurlencode($uid) . '.ics';
	}

	/**
	 * @param string $uid Known object UID.
	 * @return array{body:string, etag:string, calendar:VCalendar} Raw bytes, HTTP ETag and parsed readback.
	 */
	public function get(string $uid): array {
		$get = $this->request('GET', $this->path($uid));
		Assert::assertSame(200, $get['status']);
		Assert::assertSame(1, preg_match('/^ETag:\s*(.+)\r?$/mi', $get['headers'], $match));
		$calendar = Reader::read($get['body']);
		Assert::assertInstanceOf(VCalendar::class, $calendar);
		return ['body' => $get['body'], 'etag' => trim($match[1]), 'calendar' => $calendar];
	}

	/**
	 * @param string $uid New UID.
	 * @param string $events VEVENT blocks from an external client, LF-separated.
	 * @return array{body:string, etag:string, calendar:VCalendar} Post-plugin readback, never the proposed bytes.
	 */
	public function seed(string $uid, string $events): array {
		$ics = str_replace("\n", "\r\n", "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//External recurrence proof//EN\n"
			. str_replace('{uid}', $uid, $events) . "\nEND:VCALENDAR\n");
		$put = $this->request('PUT', $this->path($uid), $ics,
			['Content-Type: text/calendar', 'If-None-Match: *', 'X-NC-Scheduling: false']);
		Assert::assertSame(201, $put['status']);
		return $this->get($uid);
	}

	/**
	 * @param string $path Collection URI, including a guest's inbox or personal calendar.
	 * @param Credential|null $credential Reader, or the owner by default.
	 * @return array<string, string> Calendar object bytes by href, sorted for no-effect assertions.
	 */
	public function objects(string $path, ?Credential $credential = null): array {
		$reply = $this->request('PROPFIND', $path,
			'<d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getetag/></d:prop></d:propfind>',
			['Depth: 1', 'Content-Type: application/xml'], $credential);
		Assert::assertSame(207, $reply['status']);
		$xpath = self::xml($reply['body']);
		$out = [];
		foreach ($xpath->query('//d:response[d:propstat/d:status[contains(., "200")]]') as $response) {
			$href = $xpath->evaluate('string(d:href)', $response);
			// GET each child rather than trusting support for calendar-data in PROPFIND.
			if (!str_ends_with($href, '/')) {
				$get = $this->request('GET', $href, null, [], $credential);
				Assert::assertSame(200, $get['status']);
				$out[$href] = $get['body'];
			}
		}
		ksort($out);
		return $out;
	}

	/**
	 * @param string $uid Series UID in this scene's calendar.
	 * @param string $start Inclusive UTC window start, basic iCalendar format.
	 * @param string $end Exclusive UTC window end, basic iCalendar format.
	 * @param string|null $collection Alternate observed calendar collection, otherwise the owner fixture.
	 * @param Credential|null $credential Its independent reader, otherwise the fixture owner.
	 * @return list<string> Effective starts expanded by the real CalDAV server, UTC or civil DATE.
	 */
	public function expanded(string $uid, string $start, string $end, ?string $collection = null, ?Credential $credential = null): array {
		$reply = $this->request('REPORT', $collection ?? $this->calendar,
			'<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data>'
			. '<c:expand start="' . $start . '" end="' . $end . '"/></c:calendar-data></d:prop><c:filter>'
			. '<c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:prop-filter name="UID">'
			. '<c:text-match collation="i;octet">' . htmlspecialchars($uid, ENT_XML1) . '</c:text-match>'
			. '</c:prop-filter></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>', ['Depth: 1', 'Content-Type: application/xml'], $credential);
		Assert::assertSame(207, $reply['status']);
		if ($collection !== null) {
			file_put_contents('/tmp/mcp-it-observations.txt', '[calendar-independent-report] ' . json_encode([
				'uid' => $uid, 'collection' => $collection, 'body' => $reply['body'],
			], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
		}
		$data = self::xml($reply['body'])->query('//c:calendar-data');
		Assert::assertCount(1, $data);
		$calendar = Reader::read($data->item(0)->textContent);
		$out = [];
		foreach ($calendar->select('VEVENT') as $event) {
			Assert::assertSame($uid, (string)$event->UID);
			$out[] = $event->DTSTART->hasTime() ? $event->DTSTART->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
				: $event->DTSTART->getDateTime()->format('Y-m-d');
		}
		sort($out);
		return $out;
	}

	/**
	 * @param VCalendar $calendar Independent readback.
	 * @return VEvent Master even when a changed instance precedes it.
	 */
	public static function master(VCalendar $calendar): VEvent {
		$masters = array_values(array_filter($calendar->select('VEVENT'), static fn (VEvent $e): bool => !isset($e->{'RECURRENCE-ID'})));
		Assert::assertCount(1, $masters);
		return $masters[0];
	}

	/**
	 * @param array<string, mixed> $receipt MCP write receipt.
	 * @param array{body:string, etag:string, calendar:VCalendar} $read Independent authenticated GET.
	 * @return void Compares recurrence, UID and ETag without using the production receipt mapper.
	 */
	public static function assertReceipt(array $receipt, array $read): void {
		$master = self::master($read['calendar']);
		Assert::assertSame((string)$master->UID, $receipt['uid']);
		Assert::assertSame(trim($read['etag'], '"'), trim($receipt['etag'], '"'));
		$rule = isset($master->RRULE) ? (string)$master->RRULE : null;
		$dates = [];
		foreach (['RDATE', 'EXDATE'] as $name) {
			$dates[$name] = [];
			foreach ($master->select($name) as $property) {
				foreach ($property->getDateTimes(new DateTimeZone('UTC')) as $date) {
					$dates[$name][] = $property->hasTime() ? $date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM) : $date->format('Y-m-d');
				}
			}
		}
		Assert::assertSame(['rule' => $rule, 'dates' => $dates['RDATE'], 'exceptDates' => $dates['EXDATE'],
			'ends' => $rule === null || preg_match('/(?:^|;)(COUNT|UNTIL)=/', $rule) === 1], $receipt['recurrence']);
	}

	/**
	 * @param ToolReply $reply Refused public call, represented as either a tool failure or JSON-RPC error.
	 * @param string $source Expected fixed English source text, not a message read from the product under test.
	 * @param bool $beforeValidation Whether admission must precede argument validation.
	 * @return void An unrelated backend, validation or authentication error never counts as the intended refusal.
	 */
	public static function assertRefused(ToolReply $reply, string $source, bool $beforeValidation = false): void {
		Assert::assertFalse($reply->ok(), $reply->describe());
		$message = $reply->body['error']['message'] ?? $reply->text();
		Assert::assertStringContainsString($source, $message, $reply->describe());
		if ($beforeValidation) { Assert::assertStringNotContainsString('Invalid argument', $message); }
	}

	/**
	 * @param string $xml DAV multistatus response.
	 * @return \DOMXPath Namespaced reader with external entities disabled.
	 */
	private static function xml(string $xml): \DOMXPath {
		$document = new \DOMDocument();
		Assert::assertTrue($document->loadXML($xml, LIBXML_NONET));
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
		return $xpath;
	}
}
