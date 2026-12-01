<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Groups\GroupCreator;
use OCA\Mcp\Modules\Talk\Groups\ScopedGroupCreator;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomChecks;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomInitializer;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationHandler;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationPreview;
use OCA\Mcp\Modules\Talk\Initializing\ScopedFileRoomChecks;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** D2 refuses empty and nonempty scopes before room creation, with the same public answer. */
final class TalkScopeCreationTest extends TestCase {
	public function testRestrictedInitializationRefusesBothPreviewAndEffectBeforeAnyNativeCall(): void {
		foreach ([[], ['room1']] as $items) {
			$scope = ConversationScopeScene::scope($this, $items);
			$native = $this->createMock(FileRoomChecks::class);
			$native->expects($this->never())->method('check');
			$checks = new ScopedFileRoomChecks($native, $scope);
			$services = $this->createMock(TalkServices::class);
			$services->expects($this->never())->method('roomService');
			$services->expects($this->never())->method('manager');
			$logger = $this->createMock(LoggerInterface::class);
			$errors = new TalkErrors($logger);
			$preview = new InitializeFileConversationPreview(new TalkArguments(), $checks, $errors);
			try { $preview->plan(['path' => '/shared.txt'], 'alice'); $this->fail('Initialization preview admitted'); }
			catch (ToolFailure $e) { $this->assertSame(Messages::conversationNotFound(), $e->getMessage()); }
			$rooms = new TalkFileRooms($services, $this->createMock(IAppConfig::class));
			$effect = new InitializeFileConversationHandler(new TalkArguments(), new FileRoomInitializer($checks, $rooms, $logger), $errors);
			$result = $effect->handle(['path' => '/shared.txt'], 'alice');
			$this->assertTrue($result['isError']);
			$this->assertSame(Messages::conversationNotFound(), $result['content'][0]['text']);
			$this->assertSame($items, $scope->items('alice'));
		}
	}
	public function testRestrictedGroupCreationNeverCallsTheNativeCreator(): void {
		foreach ([[], ['room1']] as $items) {
			$native = $this->createMock(GroupCreator::class);
			$native->expects($this->never())->method('create');
			$groups = new ScopedGroupCreator($native, ConversationScopeScene::scope($this, $items));
			try { $groups->create('alice', 'New group', ['bob']); $this->fail('Group created'); }
			catch (\OCA\Mcp\Modules\Talk\Failures\ConversationAccessException $e) { $this->assertSame(Messages::conversationNotFound(), $e->getMessage()); }
		}
	}
	public function testRestrictedGroupPreviewRefusesBeforeResolvingOrNamingInvitees(): void {
		foreach ([[], ['room1']] as $items) {
			$native = $this->createMock(\OCA\Mcp\Modules\Talk\Locating\UserConversationResolver::class);
			$native->expects($this->never())->method('contacts');
			$scope = ConversationScopeScene::scope($this, $items);
			$users = new \OCA\Mcp\Modules\Talk\Locating\ScopedUserConversationResolver($native,
				$this->createMock(\OCA\Mcp\Modules\Talk\Locating\DirectRoomLookup::class), $this->createMock(\OCA\Mcp\Modules\Talk\Locating\ConversationResolver::class), $scope);
			$plans = $this->createMock(\OCA\Mcp\Modules\Talk\Writing\WritePreview::class);
			$plans->expects($this->never())->method('group');
			$preview = new \OCA\Mcp\Modules\Talk\Groups\CreateGroupPreview(new TalkArguments(), $users, $plans, new TalkErrors($this->createMock(LoggerInterface::class)));
			try { $preview->plan(['name' => 'New group', 'participants' => ['bob']], 'alice'); $this->fail('Group preview admitted'); }
			catch (ToolFailure $e) { $this->assertSame(Messages::conversationNotFound(), $e->getMessage()); }
			$this->assertSame($items, $scope->items('alice'));
		}
	}
	public function testUnrestrictedInitializationAndGroupsKeepTheirNativeResults(): void {
		$scope = ConversationScopeScene::scope($this, null);
		$native = $this->createMock(FileRoomChecks::class);
		$draft = new \OCA\Mcp\Modules\Talk\Initializing\FileRoomDraft(new \OCA\Mcp\Modules\Talk\Locating\FileTarget(10, 'shared.txt', '/shared.txt'), 'shared.txt');
		$native->expects($this->once())->method('check')->with('alice', '/shared.txt')->willReturn($draft);
		$this->assertSame($draft, (new ScopedFileRoomChecks($native, $scope))->check('alice', '/shared.txt'));
		$groups = $this->createMock(GroupCreator::class);
		$groups->expects($this->once())->method('create')->willReturn(['conversation_token' => 'created1']);
		$this->assertSame(['conversation_token' => 'created1'], (new ScopedGroupCreator($groups, $scope))->create('alice', 'New group', ['bob']));
	}
}
