<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use PHPUnit\Framework\TestCase;

/** A held token cannot silently change the file approved by a restricted write. */
final class ConversationAdmissionTest extends TestCase {
	public function testChangedFileBindingIsRefusedBeforeTheWriter(): void {
		$room = ConversationScopeScene::room();
		$old = new Conversation($room->room, $room->participant, '', new FileTarget(10, 'old.txt', '/old.txt'));
		$current = new Conversation($room->room, $room->participant, '', new FileTarget(11, 'new.txt', '/new.txt'));
		$resolver = $this->createMock(ConversationResolver::class);
		$resolver->method('resolveForWriting')->willReturn($current);
		$gate = new ConversationAdmission(ConversationScopeScene::scope($this, ['room1']), $resolver);
		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage('conversation not found or not accessible');
		$gate->writing('alice', $old);
	}
	public function testUnrestrictedDoesNotAddAnotherNativeLookup(): void {
		$resolver = $this->createMock(ConversationResolver::class);
		$resolver->expects($this->never())->method('resolveForWriting');
		$room = ConversationScopeScene::room();
		$this->assertSame($room, (new ConversationAdmission(ConversationScopeScene::scope($this, null), $resolver))->writing('alice', $room));
	}
}
