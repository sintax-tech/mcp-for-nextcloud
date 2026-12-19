<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Integration\DavSubscriptionStore;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, ScopedCalendarAccess, SubscriptionAccess};
use OCA\Mcp\Modules\Calendar\Reading\ListCalendarsHandler;
use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** A subscription feed URL may be its credential (#93): only its scheme and host ever leave the native store. */
final class SubscriptionSourceHostTest extends TestCase {
	private const TOKEN = 'private-0123456789abcdefSECRET';

	/** Loads the supported DAV surface used by the existing calendar adapter tests. */
	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php';
	}

	/**
	 * @param string|null $source native subscription source as stored by the DAV backend
	 * @return array{0: array<string, mixed>, 1: list<\OCA\Mcp\Platform\Dav\Calendar>} the MCP result and the calendars behind it
	 */
	private function listed(?string $source): array {
		$backend = $this->createMock(\OCA\DAV\CalDAV\CalDavBackend::class);
		$row = ['id' => 7, 'uri' => 'feed', '{DAV:}displayname' => 'Feed'];
		$backend->method('getSubscriptionsForUser')->with('principals/users/alice')->willReturn([$source === null ? $row : $row + ['source' => $source]]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($backend);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		$access = new ScopedCalendarAccess(new CalendarAccess(new FakeCalendarStore()), $scope,
			new SubscriptionAccess(new DavSubscriptionStore($container), $grants, $scope), exclusions: new NoCollectionExclusions());
		return [(new ListCalendarsHandler($access))->handle('alice', []), $access->visible('alice')];
	}

	/** A feed whose path carries the token is listed with its host only, and no output or calendar object keeps the token. */
	public function testTokenizedFeedIsListedByHostOnly(): void {
		[$result, $calendars] = $this->listed('https://calendar.google.com/calendar/ical/team%40group/' . self::TOKEN . '/basic.ics');
		self::assertStringNotContainsString(self::TOKEN, json_encode($result, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString(self::TOKEN, print_r($calendars, true));
		$rows = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('https://calendar.google.com', $rows[0]['sourceHost']);
		self::assertArrayNotHasKey('source', $rows[0]);
	}

	/**
	 * @return iterable<string, array{string, string|null, string}> native source, published host, secret part that must vanish
	 */
	public static function sources(): iterable {
		yield 'user and password' => ['https://alice:' . self::TOKEN . '@feeds.example.com/cal.ics', 'https://feeds.example.com', self::TOKEN];
		yield 'non-default port' => ['https://feeds.example.com:8443/cal.ics', 'https://feeds.example.com', '8443'];
		yield 'default port' => ['http://feeds.example.com:80/cal.ics', 'http://feeds.example.com', ':80'];
		yield 'query token' => ['https://todoist.com/calendar/feed?token=' . self::TOKEN, 'https://todoist.com', self::TOKEN];
		yield 'fragment' => ['https://p01-caldav.icloud.com/published/2/x#' . self::TOKEN, 'https://p01-caldav.icloud.com', self::TOKEN];
		yield 'upper case' => ['HTTPS://Calendar.Example.COM/' . self::TOKEN, 'https://calendar.example.com', self::TOKEN];
		yield 'IPv6 literal with port' => ['https://[2001:db8::1]:8443/' . self::TOKEN, 'https://[2001:db8::1]', '8443'];
		yield 'host only' => ['https://feeds.example.com', 'https://feeds.example.com', self::TOKEN];
		yield 'unescaped at sign in password' => ['https://alice:p@ss' . self::TOKEN . '@feeds.example.com/x', null, self::TOKEN];
		yield 'non-numeric port' => ['https://feeds.example.com:' . self::TOKEN . '/x', null, self::TOKEN];
		yield 'secret user name' => ['https://' . self::TOKEN . '@feeds.example.com/cal.ics', 'https://feeds.example.com', self::TOKEN];
		yield 'IPv4 with port' => ['https://192.0.2.10:8080/' . self::TOKEN, 'https://192.0.2.10', '8080'];
		yield 'invalid IPv4' => ['https://999.0.2.10/' . self::TOKEN, null, '999.0.2.10'];
		yield 'space in host' => ['https://feeds example.com/' . self::TOKEN, null, 'feeds example'];
		yield 'backslash in host' => ['https://feeds\\example.com/' . self::TOKEN, null, 'example.com'];
		yield 'malformed percent escape' => ['https://feeds%zz.example.com/' . self::TOKEN, null, 'example.com'];
		yield 'bracketed non-IPv6' => ['https://[abc]/' . self::TOKEN, null, 'abc'];
		yield 'empty label' => ['https://feeds..example.com/' . self::TOKEN, null, 'example.com'];
		yield 'label longer than DNS allows' => ['https://' . str_repeat('a', 64) . '.example.com/' . self::TOKEN, null, 'example.com'];
		yield 'line separator in host' => ["https://feeds\u{2028}example.com/" . self::TOKEN, null, 'example.com'];
		yield 'IDN host' => ['https://kalender.bücher.example/' . self::TOKEN, 'https://kalender.bücher.example', self::TOKEN];
		yield 'webcal scheme' => ['webcal://Calendar.Example.com:443/' . self::TOKEN . '?k=' . self::TOKEN, 'webcal://calendar.example.com', self::TOKEN];
		yield 'webcals scheme' => ['WEBCALS://user:' . self::TOKEN . '@calendar.example.com/x#' . self::TOKEN, 'webcals://calendar.example.com', self::TOKEN];
		yield 'ftp scheme' => ['ftp://calendar.example.com/' . self::TOKEN, null, self::TOKEN];
		yield 'no scheme' => ['calendar.example.com/' . self::TOKEN, null, self::TOKEN];
		yield 'no host' => ['https:///' . self::TOKEN, null, self::TOKEN];
		yield 'not a url' => ['http://:' . self::TOKEN, null, self::TOKEN];
		yield 'empty' => ['', null, 'https'];
		yield 'invisible host characters' => ["https://cal\u{200B}endar.example.com\u{202E}/" . self::TOKEN,
			'https://cal' . VisibleText::MARKER . 'endar.example.com' . VisibleText::MARKER, self::TOKEN];
	}

	/**
	 * @param string $source native subscription source
	 * @param string|null $host published stored scheme and host, or null when nothing may be published
	 * @param string $secret part of the source that must not appear anywhere in the result
	 */
	#[DataProvider('sources')]
	public function testOnlyFeedSchemeAndHostArePublished(string $source, ?string $host, string $secret): void {
		[$result, $calendars] = $this->listed($source);
		$rows = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame($host, $rows[0]['sourceHost'] ?? null);
		self::assertArrayNotHasKey('source', $rows[0]);
		self::assertStringNotContainsString($secret, json_encode($result, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString($secret, print_r($calendars, true));
	}

	/** A subscription without a native source keeps the remaining subscription fields and publishes no host. */
	public function testMissingSourcePublishesNoHost(): void {
		$rows = json_decode($this->listed(null)[0]['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(['subscription' => true, 'readOnly' => true, 'provenance' => 'untrusted-third-party-cache', 'lastUpdated' => null],
			array_intersect_key($rows[0], array_flip(['subscription', 'readOnly', 'provenance', 'lastUpdated'])));
		self::assertArrayNotHasKey('sourceHost', $rows[0]);
		self::assertArrayNotHasKey('source', $rows[0]);
	}
}
