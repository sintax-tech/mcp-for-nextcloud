<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/**
 * talk_resolve_file_conversation decides Files first (files.read, Guests, scope and every alias), then Talk (the room
 * bound to the file and the read checks of talk_read_messages), and only reads: no room is created, joined, opened
 * or marked as read, and no token is shown unless the actor may read the conversation.
 */
final class ResolveFileConversationTest extends TestCase {
	/** The not-found answer, the same for a missing, hidden or Files-refused file. */
	private const NOT_FOUND = 'file not found or not accessible';

	/** Calls a lookup is allowed to make once the file passed. */
	private const READ_ONLY_CALLS = ['granted:files.read', 'scope', 'getRoomByObject:file:42', 'read:abcd1234', 'granted:talk.reply', 'write-check:abcd1234'];

	/** @var FileConversationWorld alice's tree and rooms, with every native call recorded */
	private FileConversationWorld $world;

	/** @return void alice's /Projects/Proposal.docx, file 42, in a file room she takes part in */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
		$this->world->rooms['file:42'] = FileConversationWorld::room('abcd1234');
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments
	 * @return array<string,mixed> the tool answer
	 */
	private function resolve(array $arguments = ['path' => '/Projects/Proposal.docx']): array {
		return $this->world->handler()->handle($arguments, 'alice');
	}

	/**
	 * @param array<string,mixed> $answer tool answer
	 * @return array<string,mixed> its structured content
	 */
	private static function content(array $answer): array {
		return $answer['structuredContent'] ?? json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return void a participant gets the file, the token, the name, the native link and both access flags */
	public function testAParticipantGetsTheConversationOfTheFile(): void {
		$this->assertSame([
			'status' => 'found',
			'file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'],
			'conversation' => [
				'token' => 'abcd1234',
				'displayName' => 'Proposal.docx',
				'link' => 'https://cloud.example/spreed.Page.showCall/abcd1234',
				'access' => ['read' => true, 'write' => true],
			],
		], self::content($this->resolve()));
		$this->assertSame(self::READ_ONLY_CALLS, $this->world->calls);
	}

	/** @return void a participant who may not post sees write false, still without any lobby opening */
	public function testAReadOnlyParticipantSeesWriteFalse(): void {
		$this->world->writable = false;
		$this->assertSame(['read' => true, 'write' => false], self::content($this->resolve())['conversation']['access']);
		$this->assertNotContains('openElapsedLobby', $this->world->calls);
	}

	/** @return void a file without a room, and a room alice is not in, are the same answer: none, and no token */
	public function testNoRoomAndNoParticipationAnswerNoneWithoutToken(): void {
		$this->world->participant = false;
		$withoutParticipation = $this->resolve();
		unset($this->world->rooms['file:42']);
		$withoutRoom = $this->resolve();
		foreach ([$withoutParticipation, $withoutRoom] as $answer) {
			$this->assertSame(['status' => 'none', 'file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'],
				'conversation' => null], self::content($answer));
			$this->assertStringNotContainsString('abcd1234', json_encode($answer, JSON_THROW_ON_ERROR));
		}
	}

	/** @return void without talk.reply the conversation is still found and readable, and write is false */
	public function testWithoutTheReplyGrantWriteIsFalse(): void {
		$this->world->replyGranted = false;
		$content = self::content($this->resolve());
		$this->assertSame('found', $content['status']);
		$this->assertSame(['read' => true, 'write' => false], $content['conversation']['access']);
		$this->assertNotContains('write-check:abcd1234', $this->world->calls);
	}

	/** @return void a talk.reply grant that cannot be read is a 503, never write true */
	public function testAnUnreadableReplyGrantIsNeverWritable(): void {
		$this->world->replyGranted = null;
		$this->expectException(PolicyUnavailable::class);
		$this->resolve();
	}

	/** @return void a room whose object no longer names the file, by id or by type, is never answered for it */
	public function testARoomBoundToAnotherObjectIsNotTheConversation(): void {
		foreach ([FileConversationWorld::room('abcd1234', 'file', '43'), FileConversationWorld::room('abcd1234', 'event', '42')] as $room) {
			$this->world->rooms['file:42'] = $room;
			$this->assertNone($this->resolve());
		}
	}

	/** @return void the token read again must still name the file: a room that resolves to another object is refused */
	public function testATokenReadAgainForAnotherObjectIsNotAnswered(): void {
		foreach ([FileConversationWorld::room('abcd1234', 'file', '43'), FileConversationWorld::room('abcd1234', 'event', '42')] as $room) {
			$this->world->reread['abcd1234'] = $room;
			$this->assertNone($this->resolve());
		}
	}

	/** @return void without files.read or when Guests keeps alice out of Files, Talk is never asked */
	public function testFilesRefusalIsNotFoundAndSkipsTalk(): void {
		$this->world->filesGranted = false;
		$this->assertRefused($this->resolve());
		$this->world->filesGranted = true;
		$this->world->guestsAllow = false;
		$this->assertRefused($this->resolve());
	}

	/** @return void a hidden alias, an unreadable one, a folder, a missing file and the root are all not found */
	public function testEveryAliasMustPassAndOnlyRegularFilesCount(): void {
		$this->world->files[42][] = ['path' => '/Shared/Proposal.docx', 'visible' => false, 'readable' => true];
		$this->assertRefused($this->resolve());
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => false]];
		$this->assertRefused($this->resolve());
		foreach (['/Projects', '/Projects/Missing.docx', '/'] as $path) {
			$this->assertRefused($this->resolve(['path' => $path]));
		}
	}

	/** @return void an unreadable Files scope is a 503 before any file or room lookup */
	public function testAnUnreadableScopeFailsBeforeAnyLookup(): void {
		$this->world->scopeFailure = new PolicyUnavailable('scope');
		try {
			$this->resolve();
			$this->fail('The unreadable scope must reach the caller.');
		} catch (PolicyUnavailable) {
			$this->assertSame(['granted:files.read', 'scope'], $this->world->calls);
		}
	}

	/** @return void a path leaving alice's tree is an argument error, before Files or Talk is asked */
	public function testATraversalIsRefusedAsAnArgument(): void {
		$this->expectException(InvalidArgumentException::class);
		try {
			$this->resolve(['path' => '/Projects/../../bob/files/secret.docx']);
		} finally {
			$this->assertSame(['granted:files.read', 'scope'], $this->world->calls);
		}
	}

	/**
	 * @param array<string,mixed> $answer tool answer
	 * @return void status none, conversation null and no token anywhere in the answer
	 */
	private function assertNone(array $answer): void {
		$content = self::content($answer);
		$this->assertSame('none', $content['status']);
		$this->assertNull($content['conversation']);
		$this->assertStringNotContainsString('abcd1234', json_encode($answer, JSON_THROW_ON_ERROR));
	}

	/**
	 * @param array<string,mixed> $answer tool answer
	 * @return void the not-found error, with no Talk lookup and no token
	 */
	private function assertRefused(array $answer): void {
		$this->assertTrue($answer['isError'] ?? false);
		$this->assertStringContainsString(self::NOT_FOUND, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		$this->assertSame([], array_values(array_filter($this->world->calls, static fn (string $call): bool => !in_array($call, ['granted:files.read', 'scope'], true))));
		$this->world->calls = [];
	}
}
