<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Platform\Dav\Calendar;
use PHPUnit\Framework\TestCase;

/** The public seven-field calendar projection stays byte-identical after subscription metadata was added. */
final class CalendarProjectionTest extends TestCase {
	/** Ordinary calendars and tasks retain the exact original key order and JSON representation. */
	public function testLegacyProjectionNeverIncludesFeedMetadata(): void {
		$expected = '{"id":7,"uri":"own","name":"Own","ownerId":"alice","ownerPrincipal":"principals/users/alice","writable":true,"path":"/own/"}';
		$calendar = new Calendar(7, 'own', 'Own', 'alice', 'principals/users/alice', true, '/own/');
		self::assertSame($expected, json_encode($calendar->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		$feed = new Calendar(7, 'own', 'Own', 'alice', 'principals/users/alice', true, '/own/', true, 'https://example.invalid/private-feed', 100);
		self::assertSame($expected, json_encode($feed->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}
}
