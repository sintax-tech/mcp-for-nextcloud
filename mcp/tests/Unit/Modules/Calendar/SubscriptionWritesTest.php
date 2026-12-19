<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Locating\{SubscriptionAccess, SubscriptionStore};
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;

/** Exercises all public write families with a subscription as source or destination. */
final class SubscriptionWritesTest extends CalendarTestCase {
	private const FEED = '/remote.php/dav/calendars/alice/feed/';

	/** Adds the independently authorized subscription reader to the same access instance all drafts use. */
	protected function setUp(): void {
		parent::setUp();
		$port = $this->createMock(SubscriptionStore::class);
		$port->method('subscriptionsForPrincipal')->willReturn([
			['id' => 1, 'uri' => 'feed', 'displayName' => 'Feed', 'sourceHost' => null, 'lastUpdated' => null],
		]);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$property = new \ReflectionProperty($this->writeHandlers['calendar_create_event'], 'access');
		$access = $property->getValue($this->writeHandlers['calendar_create_event']);
		(new \ReflectionProperty($access, 'subscriptions'))->setValue($access, new SubscriptionAccess($port, $grants, $this->scope));
		$this->store->addObject(1, 'same.ics', self::ics("UID:same\nSUMMARY:Regular\nDTSTART:20260312T100000Z\nDTEND:20260312T110000Z"));
	}

	/** Both preview and confirmation reject every subscription write without invoking DAV or changing cache. */
	public function testAllWritesAndInvitationsAreRefusedWithoutEffects(): void {
		$before = $this->store->objects;
		$event = ['summary' => 'Attempt', 'start' => '2026-03-12T10:00:00Z', 'end' => '2026-03-12T11:00:00Z', 'attendees' => ['bob']];
		$calls = [
			['calendar_create_event', ['calendar' => self::FEED] + $event],
			['calendar_update_event', ['calendar' => self::FEED, 'uid' => 'same', 'attendees' => ['bob']]],
			['calendar_delete_event', ['calendar' => self::FEED, 'uid' => 'same']],
			['calendar_move_event', ['calendar' => self::FEED, 'uid' => 'same', 'targetCalendar' => self::PERSONAL]],
			['calendar_move_event', ['calendar' => self::PERSONAL, 'uid' => 'same', 'targetCalendar' => self::FEED]],
			['calendar_transfer_event', ['calendar' => self::FEED, 'uid' => 'same', 'targetCalendar' => self::PERSONAL]],
			['calendar_transfer_event', ['calendar' => self::PERSONAL, 'uid' => 'same', 'targetCalendar' => self::FEED]],
		];
		foreach ($calls as [$tool, $arguments]) {
			foreach ([false, true] as $confirmed) {
				$result = $this->call($tool, $arguments + ['confirm' => $confirmed, 'confirm_shared' => true]);
				self::assertTrue($result['isError'] ?? false, $tool);
			}
		}
		self::assertSame($before, $this->store->objects);
		self::assertSame([], $this->dav->calls);
	}
}
