<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\DavSubscriptionStore;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** A native subscription whose stored feed URL carries a secret token (#93), served through the real DAV adapter. */
final class TokenFeedFixture {
	/** Secret part of the feed URL that no output may contain. */
	public const TOKEN = 'private-feed-token-7f3a9c1e5b';

	/** Stored feed URL, with the token in the path, the query and the user information. */
	public const SOURCE = 'https://' . self::TOKEN . '@calendar.example.com/ical/' . self::TOKEN . '/basic.ics?key=' . self::TOKEN;

	/** Not instantiable: a factory of test doubles. */
	private function __construct() {}

	/**
	 * @param TestCase $case test that owns the native backend double
	 * @param int $id native subscription id
	 * @param string $uri subscription URI in the user's calendar home
	 * @param string $calendarData serialized VCALENDAR cached for the feed
	 * @return DavSubscriptionStore the production adapter over a native backend holding the tokenized source
	 */
	public static function store(TestCase $case, int $id, string $uri, string $calendarData): DavSubscriptionStore {
		require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php';
		$backend = $case->getMockBuilder(\OCA\DAV\CalDAV\CalDavBackend::class)->disableOriginalConstructor()->getMock();
		$backend->method('getSubscriptionsForUser')->willReturn([
			['id' => $id, 'uri' => $uri, '{DAV:}displayname' => 'Token feed', 'source' => self::SOURCE],
		]);
		$backend->method('calendarQuery')->willReturn(['feed.ics']);
		$backend->method('getMultipleCalendarObjects')->willReturn([
			['id' => 900, 'uri' => 'feed.ics', 'etag' => 'feed', 'calendardata' => $calendarData],
		]);
		$container = $case->getMockBuilder(ContainerInterface::class)->getMock();
		$container->method('get')->willReturn($backend);
		return new DavSubscriptionStore($container);
	}
}
