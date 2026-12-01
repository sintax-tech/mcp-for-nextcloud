<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\ScopedConversationResolver;
use PHPUnit\Framework\TestCase;

/** Refusal precedes native lookup and elapsed-lobby maintenance. */
final class ScopedConversationResolverTest extends TestCase {
	public function testExcludedRoomNeverReachesNativeReadingWritingOrLobby(): void {
		$native = $this->createMock(ConversationResolver::class);
		foreach (['resolveForReading', 'resolveForWriting', 'openElapsedLobby'] as $method) $native->expects($this->never())->method($method);
		$resolver = new ScopedConversationResolver($native, ConversationScopeScene::scope($this, ['room2']));
		foreach ([fn () => $resolver->resolveForReading('alice', 'room1'), fn () => $resolver->resolveForWriting('alice', 'room1'), fn () => $resolver->openElapsedLobby('alice', ConversationScopeScene::room())] as $call) {
			try { $call(); $this->fail('Excluded conversation admitted'); }
			catch (ConversationAccessException $e) { $this->assertSame('conversation not found or not accessible', $e->getMessage()); }
		}
	}
	public function testUnavailableIsPreservedBeforeNativeResolution(): void {
		$native = $this->createMock(ConversationResolver::class);
		$native->expects($this->never())->method('resolveForReading');
		$resolver = new ScopedConversationResolver($native, ConversationScopeScene::scope($this, new PolicyUnavailable('unavailable')));
		$this->expectException(PolicyUnavailable::class);
		$resolver->resolveForReading('alice', 'room1');
	}
}
