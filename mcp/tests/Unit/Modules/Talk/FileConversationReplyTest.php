<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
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
use OCA\Mcp\Modules\Talk\Replying\ReplyHandler;
use OCA\Mcp\Modules\Talk\Replying\ReplyPreview;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCA\Mcp\Modules\Talk\Writing\ConversationWriter;
use OCA\Mcp\Modules\Talk\Writing\WritePreview;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * talk_reply and talk_read_messages in the conversation of a file: the path is held to the token before any write
 * check, on the plan and on the confirmed call, so a mismatch reads like a missing conversation even when the other
 * room is read-only; the plan names the file; a read checks the Files scope before any lookup and reads nothing for
 * another file's path.
 */
final class FileConversationReplyTest extends TestCase {
	/** The uniform refusal of a conversation that does not exist. */
	private const NOT_FOUND = 'conversation not found or not accessible';

	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @return void file 42 is /Projects/Proposal.docx, file 43 is /Projects/Budget.ods */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
		$this->world->files[43] = [['path' => '/Projects/Budget.ods', 'visible' => true, 'readable' => true]];
	}

	/**
	 * @param Conversation|\Throwable $read what the read checks answer for the token
	 * @param Conversation|\Throwable $write what the write checks answer for the token
	 * @return ConversationResolver the resolver of one scenario
	 */
	private function resolver(Conversation|\Throwable $read, Conversation|\Throwable $write): ConversationResolver {
		$resolver = $this->createMock(ConversationResolver::class);
		$read instanceof \Throwable ? $resolver->method('resolveForReading')->willThrowException($read) : $resolver->method('resolveForReading')->willReturn($read);
		$write instanceof \Throwable ? $resolver->method('resolveForWriting')->willThrowException($write) : $resolver->method('resolveForWriting')->willReturn($write);
		return $resolver;
	}

	/**
	 * @param int|null $fileId the file the room is bound to, or null for a room of no file
	 * @return Conversation the room abcd1234
	 */
	private static function room(?int $fileId): Conversation {
		$file = $fileId === null ? null : new FileTarget($fileId, $fileId === 42 ? 'Proposal.docx' : 'Budget.ods', $fileId === 42 ? '/Projects/Proposal.docx' : '/Projects/Budget.ods');
		return new Conversation(FileConversationWorld::room('abcd1234'), new \stdClass(), 'Proposal.docx', $file);
	}

	/**
	 * @param ConversationResolver $resolver the resolver of the scenario
	 * @return array{0:ReplyPreview, 1:ReplyHandler} plan and effect of talk_reply
	 */
	private function reply(ConversationResolver $resolver): array {
		$errors = new TalkErrors($this->createMock(LoggerInterface::class));
		$draft = new ReplyDraft(new TalkArguments(), $resolver, $this->createMock(ReferenceLinker::class),
			new FileBinding($this->world->admission(), $this->world->aliases(), $resolver));
		$preview = new WritePreview($this->createMock(ConversationWriter::class), $this->createMock(FileSharer::class),
			$this->createMock(AttachmentAccess::class), new ActorNames($this->createMock(IUserManager::class)));
		return [new ReplyPreview($draft, $preview, $errors), new ReplyHandler($draft, $this->createMock(ConversationWriter::class), $resolver, $errors)];
	}

	/**
	 * @param ConversationResolver $resolver the resolver of the scenario
	 * @param array<string, mixed> $arguments the call
	 * @return array{0:string, 1:string} the refusal of the plan and of the confirmed call
	 */
	private function refusals(ConversationResolver $resolver, array $arguments): array {
		[$plans, $effects] = $this->reply($resolver);
		try {
			$plans->plan($arguments, 'alice');
			$plan = 'planned';
		} catch (ToolFailure $refusal) {
			$plan = $refusal->getMessage();
		}
		$effect = $effects->handle($arguments + ['confirm' => true], 'alice');
		return [$plan, ($effect['isError'] ?? false) ? $effect['content'][0]['text'] : 'sent'];
	}

	/** @return void a path of another room is the same refusal as a missing room, before any write check, on both calls */
	public function testAMismatchIsRefusedBeforeAnyWriteCheck(): void {
		$arguments = ['conversation_token' => 'abcd1234', 'message' => 'Please review.', 'path' => '/Projects/Proposal.docx'];
		$readOnly = new ConversationAccessException('no permission to write in this conversation');
		$missing = new ConversationAccessException(self::NOT_FOUND);
		foreach (['missing room' => [$missing, $missing], 'read-only room of no file' => [self::room(null), $readOnly],
			'read-only room of another file' => [self::room(43), $readOnly], 'closed lobby' => [$missing, $readOnly]] as $case => [$read, $write]) {
			$this->assertSame([self::NOT_FOUND, self::NOT_FOUND], $this->refusals($this->resolver($read, $write), $arguments), $case);
		}
		unset($arguments['path']);
		$legacy = 'no permission to write in this conversation';
		$this->assertSame([$legacy, $legacy], $this->refusals($this->resolver(self::room(null), $readOnly), $arguments), 'without path');
	}

	/** @return void the plan of a reply names the file in its data and in the text the user approves */
	public function testThePlanNamesTheFile(): void {
		[$plans] = $this->reply($this->resolver(self::room(42), self::room(42)));
		$plan = $plans->plan(['conversation_token' => 'abcd1234', 'message' => 'Please review.', 'path' => '/Projects/Proposal.docx'], 'alice');
		$this->assertSame(['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'], $plan['conversation']['file']);
		$this->assertStringContainsString('This is the conversation of the file **/Projects/Proposal.docx**.', (string)TalkPlanRenderer::render('talk_reply', $plan));
	}

	/**
	 * @param ConversationResolver $resolver the resolver of the scenario
	 * @param ConversationReader $reader the reader
	 * @return ReadMessagesHandler talk_read_messages
	 */
	private function read(ConversationResolver $resolver, ConversationReader $reader): ReadMessagesHandler {
		return new ReadMessagesHandler($reader, new TalkArguments(), new TalkErrors($this->createMock(LoggerInterface::class)),
			new FileBinding($this->world->admission(), $this->world->aliases(), $resolver));
	}

	/** @return void a read naming another file reads nothing; naming its own file reads as before */
	public function testAReadIsHeldToItsFile(): void {
		$reader = $this->createMock(ConversationReader::class);
		$reader->expects($this->once())->method('readMessages')->with('alice', 'abcd1234', 50)->willReturn([]);
		$handler = $this->read($this->resolver(self::room(42), self::room(42)), $reader);

		$refused = $handler->handle(['conversation_token' => 'abcd1234', 'path' => '/Projects/Budget.ods'], 'alice');
		$read = $handler->handle(['conversation_token' => 'abcd1234', 'path' => '/Projects/Proposal.docx'], 'alice');

		$this->assertSame(self::NOT_FOUND, $refused['content'][0]['text']);
		$this->assertArrayNotHasKey('isError', $read);
	}

	/** @return void an unreadable Files scope is a 503 before any lookup, with or without path, whatever the token names */
	public function testAnUnreadableScopeFailsTheReadBeforeAnyLookup(): void {
		$reader = $this->createMock(ConversationReader::class);
		$reader->method('assertReferencesAvailable')->willThrowException(new PolicyUnavailable('scope'));
		$reader->expects($this->never())->method('readMessages');
		$resolver = $this->createMock(ConversationResolver::class);
		$resolver->expects($this->never())->method('resolveForReading');
		foreach ([['conversation_token' => 'abcd1234'], ['conversation_token' => 'abcd1234', 'path' => '/Projects/Proposal.docx'],
			['conversation_token' => 'zzzz9999', 'path' => '/Projects/Proposal.docx']] as $arguments) {
			try {
				$this->read($resolver, $reader)->handle($arguments, 'alice');
				$this->fail('The unreadable scope must reach the caller.');
			} catch (PolicyUnavailable) {
				$this->assertSame([], $this->world->calls);
			}
		}
	}
}
