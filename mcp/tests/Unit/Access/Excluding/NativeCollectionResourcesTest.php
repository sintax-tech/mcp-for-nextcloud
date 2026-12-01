<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\{CalendarCollections, DeckCollections, CollectionIdentity, NativeCollectionResources};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Native metadata admission keeps rule administration independent of MCP grants and content restrictions. */
final class NativeCollectionResourcesTest extends TestCase {
	/** @return void A visible regular calendar never authorizes a subscription or board with its numeric ID. */
	public function testTypedMetadataCannotCrossAuthorizeIds(): void {
		$calendars = $this->createMock(CalendarCollections::class);
		$calendars->method('collections')->with('root')->willReturn([['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Collection']]);
		$boards = $this->createMock(DeckCollections::class); $boards->method('collections')->willReturn([]);
		$resources = new NativeCollectionResources($calendars, $boards);
		$resources->assertSelectable('root', new CollectionIdentity('calendar.collection', '7'));
		foreach (['calendar.subscription', 'deck.board'] as $kind) {
			try { $resources->assertSelectable('root', new CollectionIdentity($kind, '7')); self::fail('Collection kind was ignored'); }
			catch (\OCA\Mcp\Access\Excluding\CollectionUnavailable) { self::assertTrue(true); }
		}
	}

	/** @return void Failed native discovery never permits a guessed ID and never exposes exception details. */
	public function testNativeMetadataFailureRefusesAdmission(): void {
		$calendars = $this->createMock(CalendarCollections::class);
		$calendars->method('collections')->willThrowException(new RuntimeException('/private/feed-token'));
		$resources = new NativeCollectionResources($calendars, $this->createMock(DeckCollections::class));
		$this->expectException(PolicyUnavailable::class);
		$this->expectExceptionMessage('Collection metadata unavailable');
		$resources->assertSelectable('root', new CollectionIdentity('calendar.collection', '7'));
	}
}
