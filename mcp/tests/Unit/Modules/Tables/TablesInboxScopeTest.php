<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\TablesObjectScope;
use OCA\Mcp\Modules\Notifications\Integration\{DeckNotificationScope, NotificationsGateway, NotificationsDismissal, NotificationsSurface};
use OCP\IUserSession;
use OCP\Notification\{IManager, INotification};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Real inbox projection and pre-dismiss fetch must omit excluded Tables references before metadata/counts/effects. */
final class TablesInboxScopeTest extends TestCase {
	public function testHiddenRowsDoNotSupplyItemsOrTheTruncatedFlag(): void {
		$port = $this->createMock(TablesObjectScope::class);
		$port->method('allows')->willReturn(false);
		$note = $this->note();
		$handler = new TablesInboxHandler([8 => $note]);
		$container = $this->container($handler, $port);
		$manager = $this->createMock(IManager::class);
		$filter = $this->createMock(INotification::class);
		$filter->method('getUser')->willReturn('alice');
		$filter->method('getDateTime')->willReturn(new \DateTime('@0'));
		$manager->method('createNotification')->willReturn($filter);
		$gateway = new NotificationsGateway($container, $manager, new NotificationsSurface(TablesInboxHandler::class));
		$this->assertSame(['items' => [], 'truncated' => false], $gateway->latest('alice', 1));
	}
	public function testPreDismissFetchTreatsAnExcludedOwnedRowLikeAbsence(): void {
		$port = $this->createMock(TablesObjectScope::class);
		$port->method('allows')->with('alice', 'tables_row', '12')->willReturn(false);
		$handler = new TablesInboxHandler([8 => $this->note()]);
		$container = $this->container($handler, $port);
		$dismiss = new NotificationsDismissal($container, new NotificationsSurface(TablesInboxHandler::class),
			$this->createMock(IUserSession::class), $this->createMock(GrantPolicy::class));
		$this->assertNull((new \ReflectionMethod($dismiss, 'fetch'))->invoke($dismiss, $handler, 'alice', 8, DeckNotificationScope::batch($container, 'alice')));
		$this->assertSame(0, $handler->deletes);
	}
	public function testUnreadableTableScopeCannotBecomeAnAbsentSuccessfulDismissal(): void {
		$port = $this->createMock(TablesObjectScope::class);
		$port->method('allows')->willThrowException(new PolicyUnavailable('scope unavailable'));
		$handler = new TablesInboxHandler([8 => $this->note()]);
		$container = $this->container($handler, $port);
		$dismiss = new NotificationsDismissal($container, new NotificationsSurface(TablesInboxHandler::class),
			$this->createMock(IUserSession::class), $this->createMock(GrantPolicy::class));
		$this->expectException(PolicyUnavailable::class);
		(new \ReflectionMethod($dismiss, 'fetch'))->invoke($dismiss, $handler, 'alice', 8, DeckNotificationScope::batch($container, 'alice'));
	}
	/** @return INotification Synthetic owned note with no formatter. */
	private function note(): INotification {
		$note = $this->createMock(INotification::class);
		$note->method('getUser')->willReturn('alice');
		$note->method('getApp')->willReturn('tables');
		$note->method('getObjectType')->willReturn('tables_row');
		$note->method('getObjectId')->willReturn('12');
		$note->method('getDateTime')->willReturn(new \DateTime('@1800000000'));
		return $note;
	}
	/** @param object $handler Native-shape handler. @param TablesObjectScope $port Origin scope. @return ContainerInterface Lazy dependencies. */
	private function container(object $handler, TablesObjectScope $port): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[NotificationsSurface::HANDLER, $handler], [TablesObjectScope::class, $port]]);
		return $container;
	}
}

/** Native method prefix, with an observable forbidden effect; no invented version fixture. */
final class TablesInboxHandler {
	public int $deletes = 0;
	/** @param array<int,INotification> $rows Synthetic owned rows. */
	public function __construct(private array $rows) {}
	/** @param INotification $filter Owned filter. @param int $limit Bound. @return array<int,INotification> Native-shaped rows. */
	public function get(INotification $filter, int $limit = 200): array { return array_slice($this->rows, 0, $limit, true); }
	/** @param int $id Notification. @param string $uid Owner. @return INotification Existing owned note. */
	public function getById(int $id, string $uid): INotification { return $this->rows[$id]; }
	/** @param int $id Notification. @param string $uid Owner. @return bool Forbidden effect. */
	public function deleteById(int $id, string $uid): bool { $this->deletes++; return true; }
}
