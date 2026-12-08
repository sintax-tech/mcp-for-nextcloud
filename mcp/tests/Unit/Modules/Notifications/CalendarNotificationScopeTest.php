<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Excluding\{CalendarCollections, CalendarObjectScope, CollectionExclusions};
use OCA\Mcp\Modules\Calendar\Integration\CalendarNotificationCollections;
use OCA\Mcp\Modules\Notifications\Integration\DeckNotificationScope;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** The shared inbox filter suppresses originless native DAV reminders while any calendar exclusion exists. */
final class CalendarNotificationScopeTest extends TestCase {
	/** @return void Even a reminder of an unrelated calendar stays hidden because its UID hash has no collection origin. */
	public function testReminderIsHiddenWithAnyCalendarRuleAndVisibleWithoutRules(): void {
		$rules = true;
		$policy = $this->createMock(CollectionExclusions::class);
		$policy->method('snapshot')->willReturnCallback(static function () use (&$rules): array { return $rules ? ['calendar.collection:7' => true] : []; });
		$native = $this->createMock(CalendarCollections::class);
		$native->method('collections')->with('alice')->willReturn([['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Excluded'], ['kind' => 'calendar.collection', 'resourceId' => '8', 'name' => 'Not excluded']]);
		$policy->method('excludes')->willReturnCallback(static fn ($identity): bool => $identity->key() === 'calendar.collection:7');
		$port = new CalendarNotificationCollections($policy, $native, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($this), $this->createMock(\OCA\Mcp\Modules\Calendar\Locating\CalendarAccess::class));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(CalendarObjectScope::class)->willReturn($port);
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('dav');
		$notification->method('getObjectType')->willReturn('dav');
		$notification->method('getObjectId')->willReturn(hash('sha256', 'uid-of-an-unexcluded-calendar'));
		self::assertFalse(DeckNotificationScope::visible($container, 'alice', $notification));
		$rules = false;
		self::assertTrue(DeckNotificationScope::visible($container, 'alice', $notification));
	}
	/** @return void A rule on someone else's collection leaves this actor's reminder visible. */
	public function testUnreachableRuleDoesNotHideReminderAndReadsOnce(): void {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn('{"v":1,"rules":[{"ruleId":"other","kind":"calendar.collection","resourceId":"99","createdAt":1}]}');
		$native = $this->createMock(CalendarCollections::class);
		$native->method('collections')->with('alice')->willReturn(array_map(static fn (int $id): array => [
			'kind' => 'calendar.collection', 'resourceId' => (string)$id, 'name' => 'Calendar',
		], range(1, 40)));
		$port = new CalendarNotificationCollections(new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config), $native, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($this), $this->createMock(\OCA\Mcp\Modules\Calendar\Locating\CalendarAccess::class));
		self::assertTrue($port->allows('alice', 'dav', hash('sha256', 'uid')));
	}

	/** @return void Exact calendar and subscription identities never cross-admit the same numeric ID. */
	public function testExactCollectionIdentityIsFiltered(): void {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturn('{"v":1,"rules":[{"ruleId":"deny","kind":"calendar.collection","resourceId":"7","createdAt":1}]}');
		$native = $this->createMock(CalendarCollections::class);
		$native->method('collections')->willReturn([
			['kind' => 'calendar.collection', 'resourceId' => '7', 'name' => 'Excluded'],
			['kind' => 'calendar.collection', 'resourceId' => '8', 'name' => 'Admitted'],
			['kind' => 'calendar.subscription', 'resourceId' => '7', 'name' => 'Feed'],
		]);
		$port = new CalendarNotificationCollections(new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config), $native, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($this), $this->createMock(\OCA\Mcp\Modules\Calendar\Locating\CalendarAccess::class));
		self::assertFalse($port->allows('alice', 'calendar', '7'));
		self::assertTrue($port->allows('alice', 'calendar', '8'));
		self::assertTrue($port->allows('alice', 'subscription', '7'));
		self::assertFalse($port->allows('alice', 'subscription', '8'));
	}

	/** @return void Missing, invalid and failing Calendar ports all refuse the inbox rather than exposing reminders. */
	public function testUnavailableCalendarPortFailsClosed(): void {
		foreach (['missing', 'invalid', 'failure'] as $mode) {
			$container = $this->createMock(ContainerInterface::class);
			if ($mode === 'missing') { $container->method('get')->willThrowException(new \RuntimeException('not bound')); }
			elseif ($mode === 'invalid') { $container->method('get')->willReturn(new \stdClass()); }
			else {
				$port = $this->createMock(CalendarObjectScope::class);
				$port->method('allows')->willThrowException(new \RuntimeException('native failure'));
				$container->method('get')->willReturn($port);
			}
			$notification = $this->createMock(INotification::class);
			$notification->method('getApp')->willReturn('dav');
			$notification->method('getObjectType')->willReturn('dav');
			$notification->method('getObjectId')->willReturn('hash');
			try { DeckNotificationScope::visible($container, 'alice', $notification); self::fail('Unavailable port admitted a reminder'); }
			catch (\OCA\Mcp\Access\Policy\PolicyUnavailable) { self::assertTrue(true); }
		}
	}

}
