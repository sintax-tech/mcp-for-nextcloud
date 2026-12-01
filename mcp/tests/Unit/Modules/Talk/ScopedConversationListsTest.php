<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadCounter;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\Reading\ConversationReader;
use OCA\Mcp\Modules\Talk\Reading\RoomCandidates;
use OCA\Mcp\Modules\Talk\Reading\ScopedRoomCandidates;
use OCA\Mcp\Modules\Talk\Reading\UnreadConversations;
use OCA\Mcp\Modules\Talk\Reading\UnreadCursor;
use OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Actual list and unread projections: a hidden room contributes no metadata, counter or continuation. */
final class ScopedConversationListsTest extends TestCase {
	/** @return void A lazy source refusal is resolved before native participant or counter dependencies. */
	public function testUnavailableScopeStopsBeforeParticipantServicesAreResolved(): void {
		$services = $this->createMock(TalkServices::class);
		foreach (['participantService', 'chatManager', 'unreadMarkers', 'conversationConstants'] as $method) $services->expects($this->never())->method($method);
		$source = new class implements RoomCandidates {
			/** {@inheritDoc} */
			public function forUser(string $actor): iterable { yield from []; throw new \OCA\Mcp\Access\Policy\PolicyUnavailable(); }
		};
		$users = $this->createMock(IUserManager::class);
		$config = new InMemoryConfig(); $config->system['secret'] = 'scope-list-test';
		$unread = new UnreadConversations($services, new UnreadRoomView($users, 1), new UnreadCounter($users),
			new UnreadCursor(new PlanState($config->mock($this))), FileRoomReferences::inactive($this), $source);
		$this->expectException(\OCA\Mcp\Access\Policy\PolicyUnavailable::class);
		$unread->list('alice', 1, null);
	}
	public function testBothReadersFilterBeforeParticipantNamesCountersAndCursor(): void {
		$visible = new class {
			public string $name = 'Visible room';
			public function getToken(): string { return 'room1'; }
			public function getType(): int { return 2; }
			public function getLobbyState(): int { return 0; }
			public function getObjectType(): string { return ''; }
			public function getLastActivity(): \DateTime { return new \DateTime('@100'); }
			public function getLastMessageId(): int { return 99; }
			public function isFederatedConversation(): bool { return false; }
		};
		$hidden = new class {
			public function getToken(): string { return 'hidden1'; }
			public function __call(string $method, array $arguments): never { throw new \LogicException('Hidden metadata read: ' . $method); }
		};
		$participants = new class {
			public array $lookups = [];
			public function getParticipant(object $room, string $actor, bool $session): object {
				$this->lookups[] = $room->getToken();
				return new class {
					public function getPermissions(): int { return 0; }
					public function getAttendee(): object { return new class {
						public function getLastReadMessage(): int { return 10; }
						public function getParticipantType(): int { return 0; }
						public function isArchived(): bool { return false; }
					}; }
				};
			}
		};
		$chat = new class {
			public array $counted = [];
			public function getUnreadCount(object $room, int $marker): int { $this->counted[] = $room->getToken(); return 2; }
		};
		$services = $this->createMock(TalkServices::class);
		$services->method('participantService')->willReturn($participants);
		$services->method('chatManager')->willReturn($chat);
		$services->method('conversationConstants')->willReturn(['lobbyNone' => 0, 'lobbyIgnorePermission' => 1, 'changelogType' => 9]);
		$services->method('unreadMarkers')->willReturn(['unreadMigration' => -1, 'unreadFirstMessage' => 1]);
		$services->expects($this->never())->method('roomService');
		$native = $this->createMock(RoomCandidates::class); $native->method('forUser')->willReturn([$hidden, $visible]);
		$source = new ScopedRoomCandidates($native, ConversationScopeScene::scope($this, ['room1']));
		$users = $this->createMock(IUserManager::class);
		$view = new UnreadRoomView($users, 1); $counter = new UnreadCounter($users);
		$files = FileRoomReferences::inactive($this);
		$reader = new ConversationReader($services, $this->createMock(ConversationResolver::class), new ActorNames($users), OutputReferenceFilters::inactive($this), $counter, $view, $files, $source);
		$this->assertSame(['room1'], array_column($reader->listConversations('alice'), 'token'));
		$config = new InMemoryConfig(); $config->system['secret'] = 'scope-list-test';
		$unread = new UnreadConversations($services, $view, $counter, new UnreadCursor(new PlanState($config->mock($this))), $files, $source);
		$page = $unread->list('alice', 1, null);
		$this->assertSame(['room1'], array_column($page['conversations'], 'token'));
		$this->assertNull($page['nextCursor'], 'A hidden raw row must not manufacture another page');
		$this->assertSame(['room1', 'room1'], $participants->lookups);
		$this->assertSame(['room1', 'room1'], $chat->counted);
	}
}
