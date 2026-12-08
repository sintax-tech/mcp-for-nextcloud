<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\CalendarCollectionMetadata;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, CalendarStore, SubscriptionStore};
use OCA\Mcp\Tests\Unit\Tools\Calendar\FakeCalendarStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Administrative metadata never reads objects or emits feed URLs, and identifies regular/subscription rows separately. */
final class CalendarCollectionMetadataTest extends TestCase {
	/** @return void VEVENT/VTODO are one regular collection; a subscription with the same ID remains separate. */
	public function testOnlyNativeCollectionMetadataIsReturned(): void {
		$regular = new FakeCalendarStore();
		$regular->addCalendar('principals/users/root', 7, 'regular', 'principals/users/root');
		$regular->addCalendar('principals/users/root', 8, 'tasks', 'principals/users/root', ['components' => ['VTODO']]);
		$regular->addCalendar('principals/users/root', 9, 'trashed', 'principals/users/root', ['deleted' => true]);
		$feeds = $this->createMock(SubscriptionStore::class);
		$feeds->expects(self::once())->method('subscriptionsForPrincipal')->with('principals/users/root')->willReturn([
			['id' => 7, 'uri' => 'feed', 'displayName' => 'External collection', 'source' => 'https://secret.invalid/feed', 'lastUpdated' => null],
		]);
		$feeds->expects(self::never())->method('objects');
		$feeds->expects(self::never())->method('objectByUid');
		$feeds->expects(self::never())->method('eventUrisInRange');
		self::assertSame([
			['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'regular'],
			['kind' => 'calendar.collection', 'resourceId' => '8', 'name' => 'tasks'],
			['kind' => 'calendar.subscription', 'resourceId' => '7', 'name' => 'External collection'],
		], (new CalendarCollectionMetadata(new CalendarAccess($regular), $feeds))->collections('root'));
	}

	/** @return void A failure to enumerate feeds cannot return a misleading partial regular-only success. */
	public function testNativeFailureCannotBecomePartialMetadata(): void {
		$feeds = $this->createMock(SubscriptionStore::class);
		$feeds->method('subscriptionsForPrincipal')->willThrowException(new RuntimeException('Unavailable native service'));
		$this->expectException(RuntimeException::class);
		(new CalendarCollectionMetadata(new CalendarAccess(new FakeCalendarStore()), $feeds))->collections('root');
	}
}
