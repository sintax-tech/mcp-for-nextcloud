<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Tests\Integration\Deck\FunctionalDeckScene;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\AdminWebSession;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\UserWebSession;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;

/** Native fixtures and real HTTP observations, shared by the closed and jointly activated proofs. */
abstract class ItemProtectionHttpTestCase extends IntegrationTestCase {
	use AdminWebSession;
	use UserWebSession;

	protected ?FunctionalDeckScene $scene = null;
	/** @var array<int,list<string>> Owner, peer and outsider web cookies + CSRF. */
	protected array $sessions = [];
	/** @var list<string> Administrator web cookies + CSRF. */
	protected array $admin = [];
	/** @var array<string,mixed> Shared native board/card IDs. */
	protected array $deck;
	/** @var array<string,mixed> Native board/card invisible to the owner. */
	protected array $privateDeck;
	/** @var array<int,array<string,string>> Native event selections, owner and peer have the same UID. */
	protected array $events = [];
	/** @var array<int,string> Owned DAV collection paths, deleted before the disposable users. */
	private array $calendars = [];

	/**
	 * Focused set up boundary.
	 * @return void No value is returned.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->scene = new FunctionalDeckScene();
		foreach ([0, 1, 3] as $index) {
			$uid = $this->scene->uid($index);
			Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'en');
			Server::get(IConfig::class)->setUserValue($uid, 'core', 'timezone', 'UTC');
			$this->sessions[$index] = $this->userSession($uid, $this->scene->accounts[$uid]);
		}
		$this->admin = $this->adminSession();
		$this->deck = $this->scene->seed($this->scene->uid(0), $this->scene->uid(1));
		$this->privateDeck = $this->scene->seed($this->scene->uid(3), $this->scene->uid(1));
		$uid = 'http-event-' . bin2hex(random_bytes(8));
		foreach ([0, 1, 3] as $index) {
			$this->events[$index] = $this->seedEvent($index, $index === 3 ? $uid . '-private' : $uid);
		}
		// The personal picker is native: these MCP grants deliberately do NOT authorize its choices.
		foreach ([0, 1, 3] as $index) {
			foreach (['deck', 'calendar'] as $module) {
				Server::get(GrantPolicy::class)->setGrant($this->scene->uid($index), $module, 'read', false);
			}
		}
	}

	/**
	 * Focused tear down boundary.
	 * @return void No value is returned.
	 */
	protected function tearDown(): void {
		try {
			foreach ($this->calendars as $index => $path) {
				$response = Http::request('DELETE', Http::BASE . $path, $this->sessions[$index]);
				self::assertContains($response['status'], [204, 404]);
			}
		} finally {
			try { $this->scene?->close(); } finally { parent::tearDown(); }
		}
	}

	/**
	 * @return array<string,string> Canonical native event/occurrence selection for these three finite instances.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 * @param string $uid UID of the iCalendar event; $index selects the native session actor.
	 */
	private function seedEvent(int $index, string $uid): array {
		$uri = 'http-protection-' . bin2hex(random_bytes(5));
		$path = '/remote.php/dav/calendars/' . rawurlencode($this->scene->uid($index)) . '/' . $uri . '/';
		$xml = '<c:mkcalendar xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop>'
			. '<d:displayname>HTTP native proof</d:displayname></d:prop></d:set></c:mkcalendar>';
		$created = Http::request('MKCALENDAR', Http::BASE . $path,
			[...$this->sessions[$index], 'Content-Type: application/xml', 'Origin: http://localhost'], $xml);
		self::assertSame(201, $created['status'], 'Native collection creation must succeed before testing MCP.');
		$this->calendars[$index] = $path;
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//HTTP protection proof//EN\r\nBEGIN:VEVENT\r\n"
			. "UID:$uid\r\nDTSTAMP:20300101T000000Z\r\nDTSTART:20300101T100000Z\r\nDTEND:20300101T110000Z\r\n"
			. "RRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Private HTTP event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$put = Http::request('PUT', Http::BASE . $path . 'series.ics', [...$this->sessions[$index],
			'Content-Type: text/calendar', 'Origin: http://localhost', 'If-None-Match: *', 'X-NC-Scheduling: false'], $ics);
		self::assertSame(201, $put['status']);
		return ['calendarUri' => $uri, 'objectUri' => 'series.ics', 'uid' => $uid,
			'from' => '2030-01-01T00:00:00+00:00', 'to' => '2030-01-05T00:00:00+00:00'];
	}

	/**
	 * @return array{status:int,json:array<string,mixed>} No credentials, response headers or private server exceptions in assertion messages.
	 * @param string $method HTTP request method.
	 * @param string $path Observed application route or owned native resource path.
	 * @param list<string> $session Real cookie and CSRF headers for the admitted fixture actor.
	 * @param ?array $body JSON request payload, or null for a bodyless request.
	 */
	protected function api(string $method, string $path, array $session, ?array $body = null): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/mcp' . $path,
			[...$session, 'Accept: application/json', 'Content-Type: application/json', 'Origin: http://localhost'],
			$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
		self::assertJson($response['body'], 'The route must return JSON, not a login page or a missing-route HTML response.');
		return ['status' => $response['status'], 'json' => json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)];
	}

	/** @return string Real persisted CAS revision, never written by the fixture. */
	protected function revision(): string { return Server::get(PolicyStateMapper::class)->state()['revision']; }

	/** @return array<string,mixed> Exact policy values/revision/outbox count for no-effect assertions. */
	protected function policyState(): array {
		$config = Server::get(IAppConfig::class);
		$config->clearCache(false);
		$state = ['revision' => $this->revision()];
		foreach (['excluded_card_objects', 'excluded_calendar_objects'] as $key) {
			$state[$key] = $config->hasKey('mcp', $key, null) ? $config->getValueString('mcp', $key, '', true) : null;
		}
		$q = $this->official()->getQueryBuilder();
		$result = $q->select($q->func()->count('*'))->from(PolicyEventsMapper::TABLE)->executeQuery();
		try { $state['outbox'] = (int)$result->fetchOne(); } finally { $result->closeCursor(); }
		return $state;
	}

	/**
	 * @return array<string,mixed> Public mark request with exact native selection and no actor supplied by the client.
	 * @param string $kind Closed item family: card, event or occurrence.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 */
	protected function target(string $kind, int $index = 0): array {
		if ($kind === 'card') { return ['kind' => $kind, 'cardId' => (string)$this->deck['card']]; }
		return ['kind' => $kind] + $this->events[$index]
			+ ($kind === 'occurrence' ? ['rid' => 'instant:20300102T100000Z'] : []);
	}

	/**
	 * @return array<string,mixed> Successful mutation through the HTTP route, with canonical revision and receipt.
	 * @param string $method HTTP request method.
	 * @param string $path Observed application route or owned native resource path.
	 * @param list<string> $session Real cookie and CSRF headers for the admitted fixture actor.
	 * @param array<string,mixed> $body JSON request payload, or null for a bodyless request.
	 * @param bool $newReceipt Whether this mutation creates a new receipt rather than consuming an undo receipt.
	 */
	protected function mutate(string $method, string $path, array $session, array $body, bool $newReceipt = true): array {
		$response = $this->api($method, $path, $session, $body);
		self::assertSame(200, $response['status']);
		self::assertTrue($response['json']['changed']);
		self::assertMatchesRegularExpression('/^(0|[1-9][0-9]*)$/D', $response['json']['revision']);
		self::assertSame($this->revision(), $response['json']['revision']);
		self::assertSame(['changed', 'receiptId', 'revision'], self::keys($response['json']));
		if ($newReceipt) { self::assertNotEmpty($response['json']['receiptId']); }
		else { self::assertNull($response['json']['receiptId']); }
		return $response['json'];
	}

	/**
	 * @return array<string,mixed> Owner-only public list, including the revision from the same snapshot.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 */
	protected function marks(int $index = 0): array {
		$response = $this->api('GET', '/api/my/marks', $this->sessions[$index]);
		self::assertSame(200, $response['status']);
		self::assertSame($this->revision(), $response['json']['revision']);
		return $response['json'];
	}

	/**
	 * @return array{body:string,etag:string} Independent native GET readback, outside every MCP route.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 */
	protected function nativeEvent(int $index = 0): array {
		$response = Http::request('GET', Http::BASE . $this->calendars[$index] . 'series.ics', $this->sessions[$index]);
		self::assertSame(200, $response['status']);
		self::assertSame(1, preg_match('/^ETag:\s*(.+)\r?$/mi', $response['headers'], $match));
		return ['body' => $response['body'], 'etag' => trim($match[1])];
	}

	/**
	 * @return list<string> Keys compared independently of JSON field order.
	 * @param array<string,mixed> $value Value whose public projection or refusal is inspected.
	 */
	protected static function keys(array $value): array {
		$keys = array_keys($value);
		sort($keys);
		return $keys;
	}

	/**
	 * A semantic refusal must be generic, without revision/config/outbox effects or private error details.
	 * @param string $method HTTP request method.
	 * @param string $path Observed application route or owned native resource path.
	 * @param list<string> $session Real cookie and CSRF headers for the admitted fixture actor.
	 * @param array<string,mixed> $body JSON request payload, or null for a bodyless request.
	 * @return array Result of this operation.
	 */
	protected function refused(string $method, string $path, array $session, array $body): array {
		$before = $this->policyState();
		$response = $this->api($method, $path, $session, $body);
		self::assertSame(['status' => 404, 'json' => ['error' => 'NotFound']], $response);
		self::assertSame($before, $this->policyState());
		return $response;
	}

	/**
	 * @return array<string,mixed> One native target from the real picker, even with MCP read grants denied.
	 * @param string $kind Closed item family: card, event or occurrence.
	 * @param int $index Disposable fixture actor index: owner 0, peer 1 or outsider 3.
	 */
	protected function candidate(string $kind, int $index = 0): array {
		$query = $kind === 'card' ? ['boardId' => (string)$this->deck['board']] : $this->events[$index];
		$seen = []; $rows = [];
		do {
			$response = $this->api('GET', '/api/my/marks/candidates/' . $kind . '?' . http_build_query($query), $this->sessions[$index]);
			self::assertSame(200, $response['status']);
			self::assertLessThanOrEqual(50, count($response['json']['items']));
			$rows = array_merge($rows, array_values(array_filter($response['json']['items'], fn (array $row): bool => match ($kind) {
				'card' => (string)$row['cardId'] === (string)$this->deck['card'],
				'event' => $row['uid'] === $this->events[$index]['uid'] && $row['objectUri'] === 'series.ics',
				'occurrence' => $row['rid'] === 'instant:20300102T100000Z',
			})));
			$cursor = $response['json']['nextCursor'];
			if ($cursor !== null) {
				self::assertIsString($cursor);
				self::assertArrayNotHasKey($cursor, $seen, 'Picker cursor must progress');
				$seen[$cursor] = true; $query['cursor'] = $cursor;
				self::assertLessThan(10000, count($seen));
			}
		} while ($cursor !== null);
		self::assertCount(1, $rows, 'The native fixture must occur exactly once across the HTTP picker pages.');
		self::assertIsBool($rows[0]['markedByYou']);
		self::assertIsBool($rows[0]['protectedByAdministrator']);
		return $rows[0];
	}

	/** @return array<string,mixed> Admin response is opaque for both personal marks and administrative rules. */
	protected function directory(): array {
		$response = $this->api('GET', '/api/protections/items', $this->admin);
		self::assertSame(200, $response['status']);
		self::assertSame($this->revision(), $response['json']['revision']);
		self::assertSame(['entries', 'hasMore', 'page', 'pageSize', 'revision', 'totalRules'], self::keys($response['json']));
		foreach ($response['json']['entries'] as $entry) {
			self::assertSame(['createdAt', 'id', 'rules', 'type'], self::keys($entry));
			self::assertIsString($entry['id']);
			self::assertIsString($entry['type']);
			self::assertIsInt($entry['rules']);
			self::assertIsInt($entry['createdAt']);
		}
		$this->assertOpaque($response['json']);
		return $response['json'];
	}

	/**
	 * Verify that no native identity or personal selection appears anywhere in an admin payload.
	 * @param array<string,mixed> $payload Opaque administrative response to inspect without exposing native identity.
	 * @return void No value is returned.
	 */
	protected function assertOpaque(array $payload): void {
		$json = json_encode($payload, JSON_THROW_ON_ERROR);
		foreach ([$this->scene->uid(0), $this->scene->uid(1), $this->scene->uid(3), $this->events[0]['uid'],
			$this->events[3]['uid'], $this->events[0]['calendarUri'], 'series.ics', 'Private HTTP event',
			'instant:20300102T100000Z', 'Synthetic card'] as $private) {
			self::assertStringNotContainsString($private, $json);
		}
	}

	/** @return array<string,mixed> Fresh native card state, ignoring only the observation clock. */
	protected function nativeCard(): array {
		$value = FunctionalDeckScene::run($this->scene->uid(0), 'read', ['card' => $this->deck['card']]);
		unset($value['clock']);
		return $value;
	}
}
