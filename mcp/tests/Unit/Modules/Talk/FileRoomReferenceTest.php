<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/**
 * The listed room of a file names that file only when the actor may see it through Files, resolved in the actor's
 * own tree with every alias checked; anything else adds nothing to the projection, without a made-up link.
 */
final class FileRoomReferenceTest extends TestCase {
	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @return void alice reaches file 42 at /Projects/Proposal.docx and at /Shared/Proposal.docx */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [
			['path' => '/Shared/Proposal.docx', 'visible' => true, 'readable' => true],
			['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true],
		];
	}

	/** @return void the file of a file room, at its first alias by path, with the native Files link */
	public function testAFileRoomNamesItsFile(): void {
		$this->assertSame(['file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx',
			'link' => 'https://cloud.example/files.viewcontroller.showFile/42']],
			$this->world->reference()->project(FileConversationWorld::room('abcd1234'), 'alice'));
	}

	/** @return void a room of another object type adds nothing and never reads the Files grant */
	public function testAnotherRoomAddsNothingWithoutAskingFiles(): void {
		foreach ([FileConversationWorld::room('group123', '', ''), FileConversationWorld::room('call1234', 'event', '42'), new \stdClass()] as $room) {
			$this->assertSame([], $this->world->reference()->project($room, 'alice'));
		}
		$this->assertSame([], $this->world->calls);
	}

	/** @return void without files.read, with a hidden alias, an unreadable file or a malformed id, no file is shown */
	public function testARefusedOrUnresolvableFileAddsNothing(): void {
		$room = FileConversationWorld::room('abcd1234');
		$this->world->filesGranted = false;
		$this->assertSame([], $this->world->reference()->project($room, 'alice'));
		$this->world->filesGranted = true;
		$this->world->files[42][0]['visible'] = false;
		$this->assertSame([], $this->world->reference()->project($room, 'alice'));
		$this->world->files[42][0] = ['path' => '/Shared/Proposal.docx', 'visible' => true, 'readable' => false];
		$this->world->files[42][1]['readable'] = false;
		$this->assertSame([], $this->world->reference()->project($room, 'alice'));
		foreach (['0', '-1', '4x2', '', '99999999999999999999'] as $objectId) {
			$this->assertSame([], $this->world->reference()->project(FileConversationWorld::room('abcd1234', 'file', $objectId), 'alice'));
		}
		$this->assertSame([], $this->world->reference()->project(FileConversationWorld::room('abcd1234', 'file', '77'), 'alice'));
	}

	/** @return void an unreadable Files scope is never mistaken for a refusal of one file */
	public function testAnUnreadableScopeReachesTheListing(): void {
		$this->world->scopeFailure = new PolicyUnavailable('scope');
		$this->expectException(PolicyUnavailable::class);
		$this->world->reference()->project(FileConversationWorld::room('abcd1234'), 'alice');
	}
}
