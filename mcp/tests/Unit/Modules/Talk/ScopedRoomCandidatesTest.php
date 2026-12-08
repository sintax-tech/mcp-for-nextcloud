<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Reading\RoomCandidates;
use OCA\Mcp\Modules\Talk\Reading\ScopedRoomCandidates;
use PHPUnit\Framework\TestCase;

/** Both lists receive raw admitted rooms before any enhancement, count or cursor. */
final class ScopedRoomCandidatesTest extends TestCase {
	public function testFilteringOnlyReadsTheIdentityOfAnExcludedRoom(): void {
		$hidden = new class {
			public function getToken(): string { return 'hidden1'; }
			public function __call(string $method, array $args): never { throw new \LogicException('Excluded room enhanced: ' . $method); }
		};
		$allowed = ConversationScopeScene::room()->room;
		$native = $this->createMock(RoomCandidates::class);
		$native->method('forUser')->with('alice')->willReturn([$hidden, $allowed]);
		$rooms = new ScopedRoomCandidates($native, ConversationScopeScene::scope($this, ['room1']));
		$this->assertSame([$allowed], iterator_to_array($rooms->forUser('alice'), false));
	}
	public function testAnEmptySelectionDoesNotAskForNativeRooms(): void {
		$native = $this->createMock(RoomCandidates::class);
		$native->expects($this->never())->method('forUser');
		$rooms = new ScopedRoomCandidates($native, ConversationScopeScene::scope($this, []));
		$this->assertSame([], iterator_to_array($rooms->forUser('alice'), false));
	}
	public function testUnavailableIsNotAnEmptyNativePage(): void {
		$native = $this->createMock(RoomCandidates::class);
		$native->expects($this->never())->method('forUser');
		$rooms = new ScopedRoomCandidates($native, ConversationScopeScene::scope($this, new PolicyUnavailable('unavailable')));
		$this->expectException(PolicyUnavailable::class);
		iterator_to_array($rooms->forUser('alice'), false);
	}
	public function testUnrestrictedPreservesTheNativeOrderAndObjects(): void {
		$expected = [ConversationScopeScene::room('second')->room, ConversationScopeScene::room('first')->room];
		$native = $this->createMock(RoomCandidates::class);
		$native->method('forUser')->willReturn($expected);
		$rooms = new ScopedRoomCandidates($native, ConversationScopeScene::scope($this, null));
		$this->assertSame($expected, iterator_to_array($rooms->forUser('alice'), false));
	}
}
