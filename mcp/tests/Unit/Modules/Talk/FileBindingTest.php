<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileBinding;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A read or a reply that names a file with path holds the token to the room of that very file, resolved again through
 * Files on the call: another file's path, a room bound to no file and a file no longer reached are refused like a
 * missing conversation. Without path nothing is asked.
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
	 * @return Conversation a resolved conversation
	 */
	private static function conversation(?int $fileId): Conversation {
		$file = $fileId === null ? null : new FileTarget($fileId, 'Proposal.docx', '/Projects/Proposal.docx');
		return new Conversation(FileConversationWorld::room('abcd1234'), new \stdClass(), 'Proposal.docx', $file);
	}

	/** @return void without path nothing is resolved, for a file room or any other */
	public function testWithoutPathNothingIsAsked(): void {
		$this->resolver->expects($this->never())->method('resolveForReading');
		$this->binding()->assertBound('alice', self::conversation(42), null);
		$this->binding()->assertBound('alice', self::conversation(null), null);
		$this->binding()->assertReadable('alice', 'abcd1234', null);
		$this->assertSame([], $this->world->calls);
	}

	/** @return void the path of the room's own file passes, on a reply and on a read */
	public function testThePathOfTheRoomsFilePasses(): void {
		$this->resolver->method('resolveForReading')->willReturn(self::conversation(42));
		$this->binding()->assertBound('alice', self::conversation(42), '/Projects/Proposal.docx');
		$this->binding()->assertReadable('alice', 'abcd1234', 'Projects/Proposal.docx');
		$this->assertContains('granted:files.read', $this->world->calls);
	}

	/** @return void another file, a room of no file, a file no longer reached and no files.read are all refused */
	public function testEveryMismatchIsRefused(): void {
		$this->assertRefused(fn () => $this->binding()->assertBound('alice', self::conversation(42), '/Projects/Budget.ods'));
		$this->assertRefused(fn () => $this->binding()->assertBound('alice', self::conversation(null), '/Projects/Proposal.docx'));
		$this->resolver->method('resolveForReading')->willReturn(self::conversation(42));
		$this->assertRefused(fn () => $this->binding()->assertReadable('alice', 'abcd1234', '/Projects/Budget.ods'));
		$this->world->files[42][0]['visible'] = false;
		$this->assertRefused(fn () => $this->binding()->assertBound('alice', self::conversation(42), '/Projects/Proposal.docx'));
		$this->world->files[42][0]['visible'] = true;
		$this->world->filesGranted = false;
		$this->assertRefused(fn () => $this->binding()->assertBound('alice', self::conversation(42), '/Projects/Proposal.docx'));
	}

	/**
	 * @param callable(): void $check the binding call
	 * @return void it is refused like a missing conversation
	 */
	private function assertRefused(callable $check): void {
		try {
			$check();
			$this->fail('The binding must refuse.');
		} catch (ConversationAccessException $refusal) {
			$this->assertSame('conversation not found or not accessible', $refusal->getMessage());
		}
	}
}
