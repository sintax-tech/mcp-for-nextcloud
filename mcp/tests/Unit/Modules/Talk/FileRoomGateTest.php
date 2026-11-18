<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use PHPUnit\Framework\TestCase;

/**
 * Every conversation resolution passes the Files gate of a room bound to a file: the file must be reached through
 * Files on this very call, every alias checked, or the conversation is answered like one that does not exist. A room
 * bound to no file is never asked about Files.
 */
final class FileRoomGateTest extends TestCase {
	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @return void alice reaches file 42 at /Projects/Proposal.docx */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
	}

	/** @return void a room bound to no file, or to another kind of object, passes without asking Files */
	public function testARoomOfNoFilePassesWithoutAskingFiles(): void {
		foreach ([FileConversationWorld::room('group123', '', ''), FileConversationWorld::room('event123', 'event', '42')] as $room) {
			$this->assertNull($this->world->gate()->fileOf($room, 'alice'));
		}
		$this->assertSame([], $this->world->calls);
	}

	/** @return void the room of a reachable file carries that file */
	public function testAFileRoomCarriesItsFile(): void {
		$file = $this->world->gate()->fileOf(FileConversationWorld::room('abcd1234'), 'alice');
		$this->assertSame(['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'], $file?->toArray());
	}

	/** @return void without files.read, with a hidden alias, a revoked file or a malformed id, the room is refused */
	public function testAFileRoomTheActorCannotReachIsRefused(): void {
		$this->world->filesGranted = false;
		$this->assertRefused('42');
		$this->world->filesGranted = true;
		$this->world->files[42][] = ['path' => '/Shared/Proposal.docx', 'visible' => false, 'readable' => true];
		$this->assertRefused('42');
		unset($this->world->files[42]);
		$this->assertRefused('42');
		foreach (['0', '4x2', ''] as $objectId) {
			$this->assertRefused($objectId);
		}
	}

	/** @return void an unreadable Files scope is a 503, not a refusal of one conversation */
	public function testAnUnreadableScopeReachesTheCaller(): void {
		$this->world->scopeFailure = new PolicyUnavailable('scope');
		$this->expectException(PolicyUnavailable::class);
		$this->world->gate()->fileOf(FileConversationWorld::room('abcd1234'), 'alice');
	}

	/**
	 * @param string $objectId object id of the file room
	 * @return void the gate refuses that room like a missing conversation
	 */
	private function assertRefused(string $objectId): void {
		try {
			$this->world->gate()->fileOf(FileConversationWorld::room('abcd1234', 'file', $objectId), 'alice');
			$this->fail("The room of object $objectId must be refused.");
		} catch (ConversationAccessException $refusal) {
			$this->assertSame('conversation not found or not accessible', $refusal->getMessage());
		}
	}
}
