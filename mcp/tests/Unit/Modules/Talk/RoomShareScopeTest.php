<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCA\Mcp\Modules\Files\Sharing\RoomShareScope;
use OCA\Mcp\Modules\Files\Sharing\ShareAccess;
use OCA\Mcp\Modules\Files\Sharing\ShareFormatter;
use OCA\Mcp\Modules\Files\Sharing\ShareLister;
use OCA\Mcp\Modules\Files\Sharing\ShareRecipientResolver;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

/** Files never publish or count an excluded room recipient, even when the file itself is readable. */
final class RoomShareScopeTest extends TestCase {
	public function testRoomSharesAreFilteredBeforePaginationAndRecipientFormatting(): void {
		$tree = new FakeTree($this); $tree->addFile('/alice/files/shared.txt', 'content', 'text/plain');
		$id = $tree->nodes['/alice/files/shared.txt']['id'];
		$shares = new FakeShares($this);
		$hidden = $shares->add(['type' => IShare::TYPE_ROOM, 'with' => 'hidden1', 'node' => $id, 'withName' => 'Forbidden conversation']);
		$hidden->expects($this->never())->method('getSharedWithDisplayName');
		$hidden->expects($this->never())->method('getPermissions');
		$allowed = $shares->add(['type' => IShare::TYPE_ROOM, 'with' => 'room1', 'node' => $id, 'withName' => 'Allowed room']);
		$port = $this->createMock(TalkObjectScope::class);
		$port->method('allows')->willReturnCallback(static fn (string $actor, string $type, string $token): bool => $actor === 'alice' && $type === 'room' && $token === 'room1');
		$guard = $this->createMock(FilesAccessGuard::class); $guard->method('isVisible')->willReturn(true);
		$access = new ShareAccess($shares->manager(), $this->createMock(GrantPolicy::class), $guard, new RoomShareScope($port));
		$this->assertSame([$allowed], $access->sharesOf('alice', $tree->rootFolder()->get('shared.txt')));
		$page = $access->listMine($tree->rootFolder(), 'alice', 0, 1);
		$this->assertSame([$allowed], array_column($page['items'], 'share'));
		$this->assertFalse($page['hasMore'], 'Excluded raw shares must not manufacture another page');
		$this->assertSame([], $access->listMine($tree->rootFolder(), 'alice', 1, 1)['items']);
		$formatter = new ShareFormatter(new ShareRecipientResolver($this->createMock(IUserManager::class), $this->createMock(IGroupManager::class)), $this->createMock(IURLGenerator::class));
		$result = (new ShareLister($access, $formatter))->forPath($tree->rootFolder(), 'alice', '/shared.txt');
		$this->assertCount(1, $result['shares']);
		$this->assertSame('room1', $result['shares'][0]['with']['id']);
		$this->assertStringNotContainsString('hidden1', json_encode($result));
		$this->assertSame([], $shares->writes);
	}
	public function testOtherShareTypesDoNotAskTalkAndUnrestrictedRoomSharesRemain(): void {
		$port = $this->createMock(TalkObjectScope::class);
		$port->expects($this->once())->method('allows')->with('alice', 'room', 'room1')->willReturn(true);
		$scope = new RoomShareScope($port);
		$user = $this->createMock(IShare::class); $user->method('getShareType')->willReturn(IShare::TYPE_USER);
		$user->expects($this->never())->method('getSharedWith');
		$this->assertTrue($scope->allows('alice', $user));
		$room = $this->createMock(IShare::class); $room->method('getShareType')->willReturn(IShare::TYPE_ROOM); $room->method('getSharedWith')->willReturn('room1');
		$this->assertTrue($scope->allows('alice', $room));
	}
	/** @return void By id, preview and confirm hide an excluded own room share exactly like an absent id. */
	public function testUnshareCannotDistinguishAnExcludedRoomShareFromAnAbsentId(): void {
		$tree = new FakeTree($this); $tree->addFile('/alice/files/shared.txt', 'content', 'text/plain');
		$node = $tree->node('/alice/files/shared.txt');
		$shares = new FakeShares($this);
		$share = $shares->add(['type' => IShare::TYPE_ROOM, 'with' => 'hidden1', 'node' => $node->getId(), 'nodeObject' => $node]);
		$share->expects($this->never())->method('getSharedWithDisplayName');
		$port = $this->createMock(TalkObjectScope::class); $port->method('allows')->willReturn(false);
		$roomScope = new RoomShareScope($port);
		$guard = $this->createMock(FilesAccessGuard::class); $guard->method('isVisible')->willReturn(true);
		$manager = $shares->manager();
		$access = new ShareAccess($manager, $this->createMock(GrantPolicy::class), $guard, $roomScope);
		$config = new \OCA\Mcp\Tests\Unit\InMemoryConfig(); $config->system['secret'] = 'unshare-scope-test';
		$remover = new \OCA\Mcp\Modules\Files\Sharing\ShareRemover($access,
			new ShareRecipientResolver($this->createMock(IUserManager::class), $this->createMock(IGroupManager::class)), $manager,
			new \Psr\Log\NullLogger(), new \OCA\Mcp\Mcp\Confirmation\PlanState($config->mock($this)), $roomScope);
		foreach (['plan', 'apply'] as $operation) {
			$messages = [];
			foreach ([$share->getFullId(), 'ocinternal:999999'] as $id) {
				try { $remover->$operation($tree->rootFolder(), 'alice', ['shareId' => $id]); $this->fail('Expected a generic refusal'); }
				catch (\OCA\Mcp\Mcp\Tools\Results\ToolFailure $error) { $messages[] = $error->getMessage(); }
			}
			$this->assertSame([\OCA\Mcp\Platform\FileAccess\CommonMessages::notFound(), \OCA\Mcp\Platform\FileAccess\CommonMessages::notFound()], $messages);
		}
		$this->assertSame([], $shares->writes);
		$this->assertSame([$share], $shares->shares);
	}
	public function testUnknownTalkScopeCannotBecomeAPartialShareList(): void {
		$port = $this->createMock(TalkObjectScope::class); $port->method('allows')->willThrowException(new PolicyUnavailable('unavailable'));
		$room = $this->createMock(IShare::class); $room->method('getShareType')->willReturn(IShare::TYPE_ROOM); $room->method('getSharedWith')->willReturn('room1');
		$this->expectException(PolicyUnavailable::class);
		(new RoomShareScope($port))->allows('alice', $room);
	}
}
