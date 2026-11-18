<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Attachments\FileSharer;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\FileBinding;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\Presentation\TalkPlanRenderer;
use OCA\Mcp\Modules\Talk\Reading\ConversationReader;
use OCA\Mcp\Modules\Talk\Reading\ReadMessagesHandler;
use OCA\Mcp\Modules\Talk\ReferenceLinker;
use OCA\Mcp\Modules\Talk\Replying\ReplyDraft;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCA\Mcp\Modules\Talk\Writing\ConversationWriter;
use OCA\Mcp\Modules\Talk\Writing\WritePreview;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * talk_reply and talk_read_messages in the conversation of a file: the reply draft holds the token to the file named
 * with path on the plan and on the confirmed call, the plan names the file in its data and in its text, and a read that
 * names another file is refused before any message is read.
 */
final class FileConversationReplyTest extends TestCase {
	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @var ConversationResolver&MockObject the read and write checks, answering the room of file 42 */
	private ConversationResolver&MockObject $resolver;

	/** @return void file 42 is /Projects/Proposal.docx, file 43 is /Projects/Budget.ods; abcd1234 is the room of 42 */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
		$this->world->files[43] = [['path' => '/Projects/Budget.ods', 'visible' => true, 'readable' => true]];
		$conversation = new Conversation(FileConversationWorld::room('abcd1234'), new \stdClass(), 'Proposal.docx',
			new FileTarget(42, 'Proposal.docx', '/Projects/Proposal.docx'));
		$this->resolver = $this->createMock(ConversationResolver::class);
		$this->resolver->method('resolveForWriting')->willReturn($conversation);
		$this->resolver->method('resolveForReading')->willReturn($conversation);
	}

	/** @return FileBinding the binding over this world */
	private function binding(): FileBinding {
		return new FileBinding($this->world->admission(), $this->world->aliases(), $this->resolver);
	}

	/** @return ReplyDraft the reply draft of plan and effect */
	private function draft(): ReplyDraft {
		return new ReplyDraft(new TalkArguments(), $this->resolver, $this->createMock(ReferenceLinker::class), $this->binding());
	}

	/** @return void the draft accepts the room's own file and refuses another one, on every resolution */
	public function testTheDraftHoldsTheTokenToTheNamedFile(): void {
		$arguments = ['conversation_token' => 'abcd1234', 'message' => 'Please review the new version.'];
		$this->assertSame(42, $this->draft()->resolve('alice', $arguments + ['path' => '/Projects/Proposal.docx'])['conversation']->file?->id);
		$this->expectException(ConversationAccessException::class);
		$this->draft()->resolve('alice', $arguments + ['path' => '/Projects/Budget.ods']);
	}

	/** @return void the plan of a reply names the file in its data and in the text the user approves */
	public function testThePlanNamesTheFile(): void {
		$resolved = $this->draft()->resolve('alice', ['conversation_token' => 'abcd1234', 'message' => 'Please review the new version.']);
		$users = $this->createMock(IUserManager::class);
		$preview = new WritePreview($this->createMock(ConversationWriter::class), $this->createMock(FileSharer::class),
			$this->createMock(AttachmentAccess::class), new ActorNames($users));

		$plan = $preview->reply($resolved['conversation'], 'alice', $resolved['message'], null);

		$this->assertSame(['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'], $plan['conversation']['file']);
		$this->assertStringContainsString('This is the conversation of the file **/Projects/Proposal.docx**.', (string)TalkPlanRenderer::render('talk_reply', $plan));
	}

	/** @return void a read naming another file is refused and no message is read */
	public function testAReadNamingAnotherFileReadsNothing(): void {
		$reader = $this->createMock(ConversationReader::class);
		$reader->expects($this->never())->method('readMessages');
		$handler = new ReadMessagesHandler($reader, new TalkArguments(), new TalkErrors($this->createMock(LoggerInterface::class)), $this->binding());

		$answer = $handler->handle(['conversation_token' => 'abcd1234', 'path' => '/Projects/Budget.ods'], 'alice');

		$this->assertTrue($answer['isError'] ?? false);
		$this->assertSame('conversation not found or not accessible', $answer['content'][0]['text']);
	}

	/** @return void a read naming the room's own file reads as before */
	public function testAReadNamingItsFileReads(): void {
		$reader = $this->createMock(ConversationReader::class);
		$reader->expects($this->once())->method('readMessages')->with('alice', 'abcd1234', 50)->willReturn([]);
		$handler = new ReadMessagesHandler($reader, new TalkArguments(), new TalkErrors($this->createMock(LoggerInterface::class)), $this->binding());

		$answer = $handler->handle(['conversation_token' => 'abcd1234', 'path' => '/Projects/Proposal.docx'], 'alice');

		$this->assertArrayNotHasKey('isError', $answer);
	}
}
