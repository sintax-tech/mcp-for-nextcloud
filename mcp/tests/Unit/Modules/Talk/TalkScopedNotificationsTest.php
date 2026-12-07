<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCA\Mcp\Modules\Notifications\Integration\{NotificationsGateway, NotificationsDismissal, NotificationsSurface, DeckNotificationScope};
use OCA\Mcp\Modules\Notifications\Reading\TalkScopedNotifications;
use OCP\IUserSession;
use OCP\Notification\{IManager, INotification};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Actual list and dismiss filter Talk before metadata, projection, native page cutting or effects. */
final class TalkScopedNotificationsTest extends TestCase {
	public function testExcludedAndUnknownObjectsDoNotReachProjectionOrVisibleCounts(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->method('allows')->willReturnCallback(static fn (string $actor, string $type, string $id): bool => $actor === 'alice' && $type === 'chat' && $id === 'room1');
		[$gateway, , $handler] = $this->world([9 => $this->row('chat', 'hidden1'), 8 => $this->row('unknown', 'room1'), 7 => $this->row('chat', 'room1', true)], $port);
		$this->assertSame(['items' => [['id' => 7, 'app' => 'spreed', 'datetime' => '2027-01-15T08:00:00+00:00']], 'truncated' => false], $gateway->latest('alice', 1));
		$this->assertSame(200, $handler->readLimit);
	}
	public function testMoreVisibleRowsAndTheNativeCeilingKeepTheCommonTruncationSemantics(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->method('allows')->willReturn(true);
		[$gateway] = $this->world([9 => $this->row('chat', 'room1', true), 8 => $this->row('chat', 'room2', true)], $port);
		$this->assertTrue($gateway->latest('alice', 1)['truncated']);
		$hidden = $this->createMock(TalkObjectScope::class);
		$hidden->method('allows')->willReturn(false);
		[$gateway] = $this->world(array_fill_keys(range(1000, 1), $this->row('chat', 'hidden1')), $hidden);
		$this->assertSame(['items' => [], 'truncated' => true], $gateway->latest('alice', 1));
	}
	public function testHiddenOwnedNotificationIsAbsentBeforeDismissMetadataOrEffect(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->method('allows')->with('alice', 'chat', 'hidden1')->willReturn(false);
		[, $dismiss, $handler, $container] = $this->world([9 => $this->row('chat', 'hidden1')], $port);
		$this->assertNull((new \ReflectionMethod($dismiss, 'fetch'))->invoke($dismiss, $handler, 'alice', 9, DeckNotificationScope::batch($container, 'alice')));
		$this->assertSame(0, $handler->deletes);
	}
	public function testUnreadablePolicyStopsListAndPreDismissInsteadOfOmittingItSuccessfully(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->method('allows')->willThrowException(new PolicyUnavailable('scope unavailable'));
		[$gateway, $dismiss, $handler, $container] = $this->world([9 => $this->row('chat', 'room1')], $port);
		foreach ([fn () => $gateway->latest('alice', 1), fn () => (new \ReflectionMethod($dismiss, 'fetch'))->invoke($dismiss, $handler, 'alice', 9, DeckNotificationScope::batch($container, 'alice'))] as $call) {
			try { $call(); $this->fail('Unreadable policy answered successfully'); }
			catch (PolicyUnavailable) { $this->assertSame(0, $handler->deletes); }
		}
	}
	public function testOtherAppsNeverResolveTheTalkPort(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$row = $this->createMock(INotification::class);
		$row->method('getApp')->willReturn('other');
		$this->assertTrue(TalkScopedNotifications::visible($container, 'alice', $row));
	}
	/** @param string $type Producer. @param string $id Native identity. @param bool $visible Whether metadata may be projected. @return INotification Owned raw row. */
	private function row(string $type, string $id, bool $visible = false): INotification {
		$row = $this->createMock(INotification::class);
		foreach (['getUser' => 'alice', 'getApp' => 'spreed', 'getObjectType' => $type, 'getObjectId' => $id] as $method => $value) $row->method($method)->willReturn($value);
		if ($visible) $row->method('getDateTime')->willReturn(new \DateTime('@1800000000'));
		else $row->expects($this->never())->method('getDateTime');
		foreach (['getParsedSubject', 'getParsedMessage', 'getSubjectParameters', 'getMessageParameters'] as $method) $row->expects($this->never())->method($method);
		return $row;
	}
	/** @param array<int,INotification> $rows Raw native page. @param TalkObjectScope $port Scope decision. @return array{NotificationsGateway,NotificationsDismissal,TalkScopeInboxHandler,ContainerInterface} Actual boundaries. */
	private function world(array $rows, TalkObjectScope $port): array {
		$handler = new TalkScopeInboxHandler($rows);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[NotificationsSurface::HANDLER, $handler], [TalkObjectScope::class, $port]]);
		$filter = $this->createMock(INotification::class);
		$filter->method('getUser')->willReturn('alice');
		$filter->method('getDateTime')->willReturn(new \DateTime('@0'));
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($filter);
		$surface = new NotificationsSurface(TalkScopeInboxHandler::class);
		return [new NotificationsGateway($container, $manager, $surface), new NotificationsDismissal($container, $surface,
			$this->createMock(IUserSession::class), $this->createMock(GrantPolicy::class)), $handler, $container];
	}
}

/** Native method prefixes and an observable effect forbidden for excluded rows. */
final class TalkScopeInboxHandler {
	public int $readLimit = 0;
	public int $deletes = 0;
	/** @param array<int,INotification> $rows Existing owned rows. */
	public function __construct(private array $rows) {}
	/** @param INotification $filter Owner. @param int $limit Native bound. @return array<int,INotification> Page. */
	public function get(INotification $filter, int $limit = 200): array { $this->readLimit = $limit; return array_slice($this->rows, 0, $limit, true); }
	/** @param int $id Existing ID. @param string $user Owner. @return INotification Existing raw row. */
	public function getById(int $id, string $user): INotification { return $this->rows[$id]; }
	/** @param int $id Existing ID. @param string $user Owner. @param INotification|null $notification Raw loaded row. @return bool Forbidden deletion. */
	public function deleteById(int $id, string $user, ?INotification $notification = null): bool { $this->deletes++; return true; }
}
