<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\NotesObjectScope;
use OCA\Mcp\Modules\Notifications\Checking\NotesNotificationScope;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Notes-origin metadata and dismiss share a fail-closed port, independently of the Deck hook. */
final class NotesNotificationScopeTest extends TestCase {
	/** @return void A foreign origin never resolves the Notes port. */
	public function testOtherAppsDoNotResolveNotes(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn('deck');
		self::assertTrue(NotesNotificationScope::visible($container, 'alice', $n));
	}

	/** @return void A denied Notes origin disappears before any metadata or dismissal effect. */
	public function testNotesUsesTheTypedPort(): void {
		$port = $this->createMock(NotesObjectScope::class);
		$port->expects($this->once())->method('allows')->with('alice', 'unknown', '91')->willReturn(false);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with(NotesObjectScope::class)->willReturn($port);
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn('notes');
		$n->method('getObjectType')->willReturn('unknown');
		$n->method('getObjectId')->willReturn('91');
		self::assertFalse(NotesNotificationScope::visible($container, 'alice', $n));
	}

	/** @return void Missing bindings never yield unfiltered rows. */
	public function testMissingPortIsUnavailable(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('missing'));
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn('notes');
		$this->expectException(PolicyUnavailable::class);
		NotesNotificationScope::visible($container, 'alice', $n);
	}

	/** @return void Both native boundaries must keep the common hook before returning or mutating the row. */
	public function testInboxAndDismissBothCallTheHook(): void {
		$root = dirname((new \ReflectionClass(NotesNotificationScope::class))->getFileName(), 2) . '/Integration/';
		foreach (['NotificationsGateway.php', 'NotificationsDismissal.php'] as $file) {
			self::assertStringContainsString('NotesNotificationScope::visible($this->container, $actor, $notification)', file_get_contents($root . $file));
		}
	}
}
