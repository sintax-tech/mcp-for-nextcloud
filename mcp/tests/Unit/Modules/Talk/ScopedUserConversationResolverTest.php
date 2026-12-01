<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\DirectContact;
use OCA\Mcp\Modules\Talk\Locating\DirectRoomLookup;
use OCA\Mcp\Modules\Talk\Locating\ScopedUserConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\UserConversationResolver;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use PHPUnit\Framework\TestCase;

/** D1: preview and confirmed restricted use only a pure existing-room lookup. */
final class ScopedUserConversationResolverTest extends TestCase {
	public function testRestrictedPreviewAndUseNeverDelegateToTheCreatingResolver(): void {
		$native = $this->createMock(UserConversationResolver::class);
		$native->expects($this->never())->method('conversation');
		$native->method('target')->with('alice', 'bob')->willReturn(new DirectContact('bob', 'Bob'));
		$lookup = $this->createMock(DirectRoomLookup::class);
		$lookup->expects($this->exactly(2))->method('token')->with('alice', 'bob')->willReturn('room1');
		$acl = $this->createMock(ConversationResolver::class);
		$room = ConversationScopeScene::room();
		$acl->expects($this->exactly(2))->method('resolveForWriting')->with('alice', 'room1')->willReturn($room);
		$resolver = new ScopedUserConversationResolver($native, $lookup, $acl, ConversationScopeScene::scope($this, ['room1']));
		$this->assertSame('Bob', $resolver->target('alice', 'bob')->displayName);
		$this->assertSame($room, $resolver->conversation('alice', 'bob'));
	}
	public function testMissingAndUnselectedRoomsHaveTheSameRefusalWithoutCreation(): void {
		foreach ([null, 'room2'] as $token) {
			$native = $this->createMock(UserConversationResolver::class);
			$native->expects($this->never())->method('conversation');
			$lookup = $this->createMock(DirectRoomLookup::class);
			$lookup->method('token')->willReturn($token);
			$acl = $this->createMock(ConversationResolver::class);
			$acl->expects($this->never())->method('resolveForWriting');
			$resolver = new ScopedUserConversationResolver($native, $lookup, $acl, ConversationScopeScene::scope($this, ['room1']));
			foreach ([fn () => $resolver->target('alice', 'bob'), fn () => $resolver->conversation('alice', 'bob')] as $call) {
				try { $call(); $this->fail('Unselected direct conversation admitted'); }
				catch (ConversationAccessException $e) { $this->assertSame(Messages::conversationNotFound(), $e->getMessage()); }
			}
		}
	}
	public function testUnrestrictedDelegatesWithoutAnExtraNativeLookup(): void {
		$native = $this->createMock(UserConversationResolver::class);
		$room = ConversationScopeScene::room();
		$native->expects($this->once())->method('conversation')->with('alice', 'bob')->willReturn($room);
		$lookup = $this->createMock(DirectRoomLookup::class);
		$lookup->expects($this->never())->method('token');
		$resolver = new ScopedUserConversationResolver($native, $lookup, $this->createMock(ConversationResolver::class), ConversationScopeScene::scope($this, null));
		$this->assertSame($room, $resolver->conversation('alice', 'bob'));
	}
}
