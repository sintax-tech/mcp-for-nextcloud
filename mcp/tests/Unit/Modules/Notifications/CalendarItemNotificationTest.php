<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Excluding\{CalendarCollections, CalendarObjectScope, CollectionExclusions};
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Modules\Calendar\Integration\CalendarNotificationCollections;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Modules\Notifications\Integration\DeckNotificationScope;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Inbox consumers share actor-bound item facts per operation, without reading event content or reusing preview policy. */
final class CalendarItemNotificationTest extends TestCase {
	/** @return void A mixed page loads each policy once; personal/global checks never enumerate owners. */
	public function testMixedPageReadsEachStoreOnceAndNeverEnumeratesOwnersWithoutCommonRules(): void {
		$reads = 0;
		$raw = $this->raw(EventExclusionIdentity::personal('alice', 'hidden'));
		$items = EventRuleDoubles::fromRaw($this, static function () use (&$reads, $raw): string { $reads++; return $raw; });
		$native = $this->createMock(CalendarAccess::class);
		$native->expects(self::never())->method('visible');
		$collections = $this->createMock(CollectionExclusions::class);
		$collections->expects(self::once())->method('snapshot')->willReturn([]);
		$port = new CalendarNotificationCollections($collections, $this->createMock(CalendarCollections::class), $items, $native);
		$batch = DeckNotificationScope::batch($this->container($collections, $port), 'alice');
		self::assertTrue($batch($this->notification('deck', 'board', '7')));
		foreach (range(1, 30) as $i) {
			self::assertFalse($batch($this->notification('dav', 'dav', hash('sha256', 'hidden'))));
			self::assertTrue($batch($this->notification('calendar', 'dav', hash('sha256', 'visible'))));
		}
		// Presence-aware config reads the key once after its separate hasKey check.
		self::assertSame(2, $reads);
	}

	/** @return void Common owner metadata is enumerated once per batch, and only native reachable owners count. */
	public function testCommonRuleUsesOneNativeOwnerEnumerationForThePage(): void {
		$raw = $this->raw(EventExclusionIdentity::administrative('common', 'hidden', 'bob'));
		$collections = $this->createMock(CollectionExclusions::class);
		$collections->method('snapshot')->willReturn([]);
		$native = $this->createMock(CalendarAccess::class);
		$native->expects(self::once())->method('visible')->with('alice', 'VEVENT')->willReturn([
			new Calendar(7, 'shared', 'Shared', 'bob', 'principals/users/bob', false, '/shared/'),
		]);
		$port = new CalendarNotificationCollections($collections, $this->createMock(CalendarCollections::class), EventRuleDoubles::fromRaw($this, static fn () => $raw), $native);
		$batch = DeckNotificationScope::batch($this->container($collections, $port), 'alice');
		foreach (range(1, 20) as $i) { self::assertFalse($batch($this->notification('dav', 'dav', hash('sha256', 'hidden')))); }
		self::assertTrue($batch($this->notification('dav', 'dav', hash('sha256', 'different'))));
	}

	/** @return void A new apply operation rereads policy; its readback reuses only its own operation context. */
	public function testNewOperationDoesNotReusePreviewAndItsReadbackDoesNotReread(): void {
		$reads = 0; $raw = null;
		$items = EventRuleDoubles::fromRaw($this, static function () use (&$reads, &$raw): ?string { $reads++; return $raw; });
		$collections = $this->createMock(CollectionExclusions::class); $collections->method('snapshot')->willReturn([]);
		$native = $this->createMock(CalendarAccess::class); $native->expects(self::never())->method('visible');
		$container = $this->container($collections, new CalendarNotificationCollections($collections, $this->createMock(CalendarCollections::class), $items, $native));
		$notification = $this->notification('dav', 'dav', hash('sha256', 'hidden'));
		$preview = DeckNotificationScope::batch($container, 'alice');
		self::assertTrue($preview($notification));
		$raw = $this->raw(EventExclusionIdentity::administrative('scheduled', 'hidden', null));
		$apply = DeckNotificationScope::batch($container, 'alice');
		self::assertFalse($apply($notification));
		self::assertFalse($apply($notification));
		self::assertSame(3, $reads);
	}

	/** @return void A context cannot cross actors and native failures lose their private exception chain. */
	public function testForeignContextAndIndeterminateNativeFactsFailClosed(): void {
		$collections = $this->createMock(CollectionExclusions::class); $collections->method('snapshot')->willReturn([]);
		$raw = null;
		$native = $this->createMock(CalendarAccess::class);
		$native->method('visible')->willThrowException(new \RuntimeException('private native owner'));
		$port = new CalendarNotificationCollections($collections, $this->createMock(CalendarCollections::class), EventRuleDoubles::fromRaw($this, static function () use (&$raw): ?string { return $raw; }), $native);
		$context = $port->context('alice');
		try { $port->allows('bob', 'dav', hash('sha256', 'uid'), null, $context); self::fail('Cross-actor context admitted'); }
		catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		$raw = $this->raw(EventExclusionIdentity::administrative('common', 'uid', 'bob'));
		try { DeckNotificationScope::visible($this->container($collections, $port), 'alice', $this->notification('dav', 'dav', hash('sha256', 'uid'))); self::fail('Native uncertainty became empty owners'); }
		catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private native owner', $error->getMessage());
		}
	}

	/** @param EventExclusionIdentity $identity Strict identity. @return string Complete native-policy document. */
	private function raw(EventExclusionIdentity $identity): string {
		return (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
	}

	/** @param CollectionExclusions $collections Shared policy. @param CalendarObjectScope $calendar Real native admission. @return ContainerInterface Exact ports. */
	private function container(CollectionExclusions $collections, CalendarObjectScope $calendar): ContainerInterface {
		$deck = $this->createMock(DeckObjectScope::class); $deck->method('allows')->willReturn(true);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			CollectionExclusions::class => $collections, CalendarObjectScope::class => $calendar, DeckObjectScope::class => $deck,
			default => throw new \RuntimeException('Unexpected service'),
		});
		return new \OCA\Mcp\Tests\Unit\Modules\Deck\CardProtectionContainer($container, new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
	}

	/** @param string $app Native app. @param string $type Native type. @param string $id Native opaque ID. @return INotification No formatter is read. */
	private function notification(string $app, string $type, string $id): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn($app); $notification->method('getObjectType')->willReturn($type); $notification->method('getObjectId')->willReturn($id);
		return $notification;
	}
}
