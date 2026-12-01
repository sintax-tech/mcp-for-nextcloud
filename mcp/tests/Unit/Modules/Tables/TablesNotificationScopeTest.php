<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\TablesObjectScope;
use OCA\Mcp\Modules\Notifications\Checking\TablesNotificationScope;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** The cross-module boundary is an Access port and never a Tables native formatter. */
final class TablesNotificationScopeTest extends TestCase {
	public function testOnlyTablesUsesTheLazyOriginPort(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$note = $this->createMock(INotification::class);
		$note->method('getApp')->willReturn('calendar');
		$this->assertTrue(TablesNotificationScope::visible($container, 'alice', $note));
	}
	public function testExcludedTableNoteIsNotProjectedOrDismissible(): void {
		$port = $this->createMock(TablesObjectScope::class);
		$port->expects($this->once())->method('allows')->with('alice', 'tables_row', '8')->willReturn(false);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(TablesObjectScope::class)->willReturn($port);
		$note = $this->note();
		$this->assertFalse(TablesNotificationScope::visible($container, 'alice', $note));
	}
	public function testMissingPortFailsClosedInsteadOfShowingOpaqueMetadata(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('unbound'));
		$this->expectException(PolicyUnavailable::class);
		TablesNotificationScope::visible($container, 'alice', $this->note());
	}
	/** @return INotification Owned Tables note. */
	private function note(): INotification {
		$note = $this->createMock(INotification::class);
		$note->method('getApp')->willReturn('tables');
		$note->method('getObjectType')->willReturn('tables_row');
		$note->method('getObjectId')->willReturn('8');
		return $note;
	}
}
