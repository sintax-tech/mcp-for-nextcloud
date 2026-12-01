<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Integration\TalkScopeResources;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Reading\RoomCandidates;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Management reads native names independently of MCP scope, without history, counts or mutation. */
final class TalkScopeResourcesTest extends TestCase {
	public function testSourceOnlyNamesNativeParticipantsAndKeepsExactTokens(): void {
		$room = new class {
			public string $name = 'Native collection';
			public function getToken(): string { return '0123456789'; }
			public function getType(): int { return 2; }
			public function getObjectType(): string { return ''; }
			public function __call(string $name, array $args): never { throw new \LogicException('No history, counts or maintenance: ' . $name); }
		};
		$native = $this->createMock(RoomCandidates::class); $native->method('forUser')->with('alice')->willReturn([$room]);
		$participants = new class { public function getParticipant(object $room, string $user, bool $session): object { return new \stdClass(); } };
		$services = $this->createMock(TalkServices::class);
		$services->method('participantService')->willReturn($participants);
		$services->method('conversationConstants')->willReturn(['changelogType' => 9]);
		$services->expects($this->never())->method('roomService');
		$services->expects($this->never())->method('chatManager');
		$services->expects($this->never())->method('filesUtil');
		$source = new TalkScopeResources($native, $services, new UnreadRoomView($this->createMock(IUserManager::class), 1));
		$item = ['id' => '0123456789', 'name' => 'Native collection', 'path' => null, 'excluded' => false];
		$this->assertSame(['items' => [$item], 'parent' => null], $source->candidates('alice', 'talk', null));
		$this->assertSame(['missing'], $source->inaccessible('alice', 'talk', ['missing', '0123456789']));
		$this->assertSame(['0123456789' => $item], $source->named('alice', 'talk', ['0123456789']));
	}
	public function testNativeFailureIsNotAPartialList(): void {
		$native = $this->createMock(RoomCandidates::class);
		$native->method('forUser')->willThrowException(new \RuntimeException('native read failed'));
		$source = new TalkScopeResources($native, $this->createMock(TalkServices::class), new UnreadRoomView($this->createMock(IUserManager::class), 1));
		$this->expectException(\RuntimeException::class);
		$source->candidates('alice', 'talk', null);
	}
}
