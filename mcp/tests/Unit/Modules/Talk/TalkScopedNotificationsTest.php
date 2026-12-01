<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCA\Mcp\Modules\Notifications\Reading\TalkScopedNotifications;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/** The Talk object port runs before projection and visible-only truncation, never after JSON construction. */
final class TalkScopedNotificationsTest extends TestCase {
	public function testExcludedAndUnknownObjectsDoNotReachProjectionOrCounts(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$seen = [];
		$port->method('allows')->willReturnCallback(function ($actor, $type, $id) use (&$seen): bool {
			$seen[] = 'gate:' . $type . ':' . $id;
			return $actor === 'alice' && $type === 'chat' && $id === 'room1';
		});
		$rows = [9 => $this->row('chat', 'hidden1'), 8 => $this->row('unknown', 'room1'), 7 => $this->row('chat', 'room1')];
		$result = (new TalkScopedNotifications($port))->project('alice', $rows, 3, function (int $id, INotification $row) use (&$seen): array {
			$seen[] = 'project:' . $id;
			$this->assertSame(7, $id);
			return ['id' => $id];
		});
		$this->assertSame(['items' => [['id' => 7]], 'truncated' => false], $result);
		$this->assertSame(['gate:chat:hidden1', 'gate:unknown:room1', 'gate:chat:room1', 'project:7'], $seen);
	}
	public function testOtherAppsDoNotUseTheTalkPort(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->expects($this->never())->method('allows');
		$row = $this->createMock(INotification::class);
		$row->method('getApp')->willReturn('other');
		$result = (new TalkScopedNotifications($port))->project('alice', [4 => $row], 1, static fn (int $id): array => ['id' => $id]);
		$this->assertSame(['items' => [['id' => 4]], 'truncated' => true], $result);
	}
	/** @param string $type raw producer @param string $id raw identity @return INotification raw notification */
	private function row(string $type, string $id): INotification {
		$row = $this->createMock(INotification::class);
		$row->method('getApp')->willReturn('spreed');
		$row->method('getObjectType')->willReturn($type);
		$row->method('getObjectId')->willReturn($id);
		$row->expects($this->never())->method('getParsedSubject');
		$row->expects($this->never())->method('getDateTime');
		return $row;
	}
}
