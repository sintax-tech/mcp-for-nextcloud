<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Modules\Notifications\Integration\DeckNotificationScope;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * SC-DK: a Deck notification about a board outside the caller's board scope is neither listed nor dismissable, and
 * leaves no count: the inbox answers as if it were not there. Other apps are never asked about, and the Deck port is
 * resolved only for a Deck notification.
 */
final class DeckNotificationScopeTest extends TestCase {
	private function notification(string $app, string $type, string $id): INotification {
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn($app);
		$n->method('getObjectType')->willReturn($type);
		$n->method('getObjectId')->willReturn($id);
		return $n;
	}

	/** @param array<string, bool>|\Throwable $answers allows() by "type:id" */
	private function container(array|\Throwable $answers, int $gets): ContainerInterface {
		$port = $this->createMock(DeckObjectScope::class);
		$call = $port->method('allows');
		$answers instanceof \Throwable ? $call->willThrowException($answers)
			: $call->willReturnCallback(static fn (string $uid, string $type, string $id): bool => $uid === 'alice' && ($answers["$type:$id"] ?? false));
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->exactly($gets))->method('get')->with(DeckObjectScope::class)->willReturn($port);
		return new \OCA\Mcp\Tests\Unit\Modules\Deck\CardProtectionContainer($container, new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
	}

	public function testDeckNotificationsFollowTheBoardScope(): void {
		$container = $this->container(['card:70' => true, 'board:7' => true], 3);
		$this->assertTrue(DeckNotificationScope::visible($container, 'alice', $this->notification('deck', 'card', '70')));
		$this->assertTrue(DeckNotificationScope::visible($container, 'alice', $this->notification('deck', 'board', '7')));
		$this->assertFalse(DeckNotificationScope::visible($container, 'alice', $this->notification('deck', 'card', '80')));
	}

	public function testOtherAppsNeverResolveTheDeckPort(): void {
		$container = $this->container([], 0);
		foreach (['files', 'spreed', 'Deck', ''] as $app) {
			$this->assertTrue(DeckNotificationScope::visible($container, 'alice', $this->notification($app, 'card', '80')), $app);
		}
	}

	public function testAnUnreadableScopeOrMissingPortIsUnavailableNeverListed(): void {
		$this->expectException(PolicyUnavailable::class);
		DeckNotificationScope::visible($this->container(new PolicyUnavailable('Resource scope unavailable'), 1), 'alice', $this->notification('deck', 'card', '70'));
	}

	public function testAPortThatCannotBeResolvedIsUnavailable(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no binding'));
		$this->expectException(PolicyUnavailable::class);
		DeckNotificationScope::visible($container, 'alice', $this->notification('deck', 'card', '70'));
	}

	/** The inbox listing and the dismiss lookup both pass every row through the filter, before any projection. */
	public function testTheListingAndTheDismissLookupApplyTheFilter(): void {
		$root = __DIR__ . '/../../../../lib/Modules/Notifications/Integration/';
		foreach (['NotificationsGateway.php', 'NotificationsDismissal.php'] as $file) {
			$this->assertStringContainsString('DeckNotificationScope::batch($this->container, $actor)', (string)file_get_contents($root . $file), $file);
		}
	}
}
