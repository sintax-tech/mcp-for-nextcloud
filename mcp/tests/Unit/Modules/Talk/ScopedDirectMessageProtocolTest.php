<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentMessage;
use OCA\Mcp\Modules\Talk\Attachments\FileSharer;
use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Integration\NativeDirectRoomLookup;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\ScopedUserConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\UserConversationResolver;
use OCA\Mcp\Modules\Talk\Messaging\MessageUserHandler;
use OCA\Mcp\Modules\Talk\Messaging\MessageUserPreview;
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCA\Mcp\Modules\Talk\Writing\ScopedConversationWriter;
use OCA\Mcp\Modules\Talk\Writing\ScopedWritePreview;
use OCA\Mcp\Modules\Talk\Writing\WritePreview;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Actual preview and handler, native account checks and native-call spies, without a registry double. */
final class ScopedDirectMessageProtocolTest extends TestCase {
	public function testRestrictedPreviewNeverFillsAndTheAdmittedEffectFillsOnlyTheExistingOneToOne(): void {
		$room = ConversationScopeScene::room();
		$effects = new class {
			public int $creates = 0;
			public int $fills = 0;
			public function createOneToOneConversation(mixed ...$args): never { $this->creates++; throw new \LogicException('Forbidden create'); }
			public function ensureOneToOneRoomIsFilled(mixed ...$args): void { $this->fills++; }
		};
		$manager = new class($room->room) {
			public function __construct(private object $room) {}
			public function getOne2OneRoom(string $actor, string $target): object { return $this->room; }
		};
		$comment = $this->createMock(IComment::class); $comment->method('getId')->willReturn('19');
		$chat = new class($comment) {
			public int $sends = 0;
			public function __construct(private IComment $comment) {}
			public function sendMessage(mixed ...$args): IComment { $this->sends++; return $this->comment; }
		};
		$services = $this->createMock(TalkServices::class);
		$services->method('manager')->willReturn($manager);
		$services->method('roomService')->willReturn($effects);
		$services->method('participantService')->willReturn($effects);
		$services->method('chatManager')->willReturn($chat);
		$services->method('conversationConstants')->willReturn(['actorUsers' => 'users']);
		$user = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class); $users->method('get')->willReturn($user); $users->method('getDisplayName')->willReturn('Bob');
		$shares = $this->createMock(IManager::class); $shares->method('currentUserCanEnumerateTargetUser')->willReturn(true);
		$scope = ConversationScopeScene::scope($this, ['room1']);
		$rooms = $this->createMock(ConversationResolver::class); $rooms->method('resolveForWriting')->willReturn($room);
		$nativeUsers = new UserConversationResolver($services, $users, $shares, new UnreadRoomView($users, 1));
		$direct = new ScopedUserConversationResolver($nativeUsers, new NativeDirectRoomLookup($services), $rooms, $scope);
		$admission = new ConversationAdmission($scope, $rooms);
		$clock = $this->createMock(ITimeFactory::class); $clock->method('getDateTime')->willReturn(new \DateTime('2026-12-01T12:00:00Z'));
		$attachments = $this->createMock(AttachmentAccess::class);
		$writer = new ScopedConversationWriter($services, $clock, new AttachmentMessage(), $attachments, $scope, $admission);
		$preview = new ScopedWritePreview(new WritePreview($writer, $this->createMock(FileSharer::class), $attachments, new ActorNames($users)), $scope, $admission, $direct);
		$errors = new TalkErrors($this->createMock(LoggerInterface::class));
		$arguments = ['user' => 'bob', 'message' => 'Approved message'];
		$plan = (new MessageUserPreview(new TalkArguments(), $direct, $preview, $errors))->plan($arguments, 'alice');
		$this->assertTrue($plan['requiresConfirmation']);
		$this->assertSame(0, $effects->creates);
		$this->assertSame(0, $effects->fills);
		$this->assertSame(0, $chat->sends);
		$result = (new MessageUserHandler(new TalkArguments(), $direct, $writer, $errors))->handle($arguments, 'alice');
		$this->assertFalse($result['isError'] ?? false);
		$this->assertSame(1, $chat->sends);
		$this->assertSame(0, $effects->creates);
		$this->assertSame(1, $effects->fills);
	}
}
