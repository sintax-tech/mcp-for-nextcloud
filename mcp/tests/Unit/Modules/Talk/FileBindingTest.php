<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileBinding;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A read or a reply that names a file with path holds the token to the room of that very file: the Files grant and
 * scope first, then the file, then the room with the read checks only. Another file's path, a room bound to no file
 * and a file no longer reached are refused like a missing conversation. Without path nothing is asked.
 */
final class FileBindingTest extends TestCase {
	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @var ConversationResolver&MockObject the read checks of talk_read_messages */
	private ConversationResolver&MockObject $resolver;

	/** @return void files 42 (/Projects/Proposal.docx) and 43 (/Projects/Budget.ods) */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
		$this->world->files[43] = [['path' => '/Projects/Budget.ods', 'visible' => true, 'readable' => true]];
		$this->resolver = $this->createMock(ConversationResolver::class);
	}

	/** @return FileBinding the binding over this world */
	private function binding(): FileBinding {
		return new FileBinding($this->world->admission(), $this->world->aliases(), $this->resolver);
	}

	/**
	 * @param int|null $fileId the file the room is bound to, or null for a room of no file
	 * @return void the resolver answers that room for abcd1234
	 */
	private function givenRoomOf(?int $fileId): void {
		$file = $fileId === null ? null : new FileTarget($fileId, 'Proposal.docx', '/Projects/Proposal.docx');
		$this->resolver->method('resolveForReading')->willReturn(new Conversation(FileConversationWorld::room('abcd1234'), new \stdClass(), 'n', $file));
	}

	/** @return void without path nothing is resolved */
	public function testWithoutPathNothingIsAsked(): void {
		$this->resolver->expects($this->never())->method('resolveForReading');
		$this->binding()->assertBound('alice', 'abcd1234', null);
		$this->assertSame([], $this->world->calls);
	}

	/** @return void the path of the room's own file passes, with or without the leading slash */
	public function testThePathOfTheRoomsFilePasses(): void {
		$this->givenRoomOf(42);
		$this->binding()->assertBound('alice', 'abcd1234', '/Projects/Proposal.docx');
		$this->binding()->assertBound('alice', 'abcd1234', 'Projects/Proposal.docx');
		$this->assertContains('granted:files.read', $this->world->calls);
	}

	/** @return void another file and a room of no file are refused like a missing conversation */
	public function testAnotherFileOrARoomOfNoFileIsRefused(): void {
		$this->givenRoomOf(42);
		$this->assertRefused('/Projects/Budget.ods');
		$resolver = $this->createMock(ConversationResolver::class);
		$resolver->method('resolveForReading')->willReturn(new Conversation(FileConversationWorld::room('abcd1234'), new \stdClass()));
		$this->resolver = $resolver;
		$this->assertRefused('/Projects/Proposal.docx');
	}

	/** @return void a file no longer reached, or no files.read, refuses before the room is looked up */
	public function testAFileNotReachedRefusesBeforeTheRoom(): void {
		$this->resolver->expects($this->never())->method('resolveForReading');
		$this->world->files[42][0]['visible'] = false;
		$this->assertRefused('/Projects/Proposal.docx');
		$this->world->files[42][0]['visible'] = true;
		$this->world->filesGranted = false;
		$this->assertRefused('/Projects/Proposal.docx');
	}

	/** @return void an unreadable Files scope is a 503 before the room is looked up */
	public function testAnUnreadableScopeFailsBeforeTheRoom(): void {
		$this->resolver->expects($this->never())->method('resolveForReading');
		$this->world->scopeFailure = new PolicyUnavailable('scope');
		$this->expectException(PolicyUnavailable::class);
		$this->binding()->assertBound('alice', 'abcd1234', '/Projects/Proposal.docx');
	}

	/**
	 * @param string $path the file the call names
	 * @return void the binding refuses it like a missing conversation
	 */
	private function assertRefused(string $path): void {
		try {
			$this->binding()->assertBound('alice', 'abcd1234', $path);
			$this->fail('The binding must refuse.');
		} catch (ConversationAccessException $refusal) {
			$this->assertSame('conversation not found or not accessible', $refusal->getMessage());
		}
	}
}
