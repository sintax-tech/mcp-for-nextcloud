<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentMessage;
use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Writing\ScopedConversationWriter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use PHPUnit\Framework\TestCase;

/** D1 spies the real writer path, where the legacy writer fills participants before sending. */
final class ScopedConversationWriterTest extends TestCase {
	public function testRestrictedSendingNeverFillsParticipantsButUnrestrictedStillDoes(): void {
		foreach ([['room1'], null] as $items) {
			$participants = new class {
				public int $fills = 0;
				public function ensureOneToOneRoomIsFilled(object $room): void { $this->fills++; }
			};
			$comment = $this->createMock(IComment::class);
			$comment->method('getId')->willReturn('19');
			$chat = new class($comment) {
				public int $sends = 0;
				public function __construct(private IComment $comment) {}
				public function sendMessage(mixed ...$args): IComment { $this->sends++; return $this->comment; }
			};
			$services = $this->createMock(TalkServices::class);
			$services->expects($this->never())->method('roomService');
			$services->method('participantService')->willReturn($participants);
			$services->method('chatManager')->willReturn($chat);
			$services->method('conversationConstants')->willReturn(['actorUsers' => 'users']);
			$clock = $this->createMock(ITimeFactory::class);
			$clock->method('getDateTime')->willReturn(new \DateTime('2026-12-01T12:00:00Z'));
			$scope = ConversationScopeScene::scope($this, $items);
			$acl = $this->createMock(ConversationResolver::class);
			$room = ConversationScopeScene::room();
			$acl->method('resolveForWriting')->willReturn($room);
			$writer = new ScopedConversationWriter($services, $clock, new AttachmentMessage(), $this->createMock(AttachmentAccess::class), $scope, new ConversationAdmission($scope, $acl));
			$this->assertSame(['conversation_token' => 'room1', 'messageId' => 19], $writer->reply($room, 'alice', 'Approved text'));
			$this->assertSame(1, $chat->sends);
			$this->assertSame($items === null ? 1 : 0, $participants->fills);
		}
	}
}
