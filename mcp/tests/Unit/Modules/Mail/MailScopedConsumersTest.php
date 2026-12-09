<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use Closure;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailSaveReader;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\{MailCardSourceSteps, MailMeetingSearch};
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\Reading\{MailAttachmentTools, MailMessageReading};
use OCA\Mcp\Modules\Mail\Writing\{MailSaveBudget, MailSaveContext, MailSavePreflight, SaveAttachmentHandler, SaveAttachmentPreview};
use OCA\Mcp\Platform\FileAccess\{FileReplacement, NewFileDestination};
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMimePart, MailTestModule};
use OCP\{IConfig, ITempManager, IUser, IUserManager};
use PHPUnit\Framework\TestCase;

/** Attachment and workflow entry points retain the same scope as the published Mail message read. */
final class MailScopedConsumersTest extends TestCase {
	/** Real Mail work over native API doubles and a mutable operation allow-list. */
	private MailScopeWorld $world;

	/** @return void native account 11 is admitted, account 22 is another own account outside the allow-list */
	protected function setUp(): void { $this->world = new MailScopeWorld($this); }

	/** @return void meeting candidates never include hidden folders or messages in their count/budget input */
	public function testMeetingSearchAndFolderPortUseTheFilteredBoundaries(): void {
		$w = $this->world;
		$port = new MailMeetingSearch($this->access(), $this->reading(), $w->accounts, $w->messages);
		$folders = $port->folders('alice'); sort($folders);
		self::assertSame([1, 4, 5], $folders);
		$out = json_decode($port->search('alice', [])['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame([50], array_column($out['messages'], 'id'));
		$w->allowed = [];
		self::assertSame([], $port->folders('alice'));
		self::assertSame([], $w->app->imapCommands());
	}

	/** @return void routine preparation sees exactly selected mailbox ids, without sibling budget/count input */
	public function testMeetingPreparationOnlyUsesSelectedFoldersWithinAnAccount(): void {
		$w = $this->world;
		$w->allowed = ['mailbox:11:1'];
		$port = new MailMeetingSearch($this->access(), $this->reading(), $w->accounts, $w->messages);
		self::assertSame([1], $port->folders('alice'));
		$out = json_decode($port->search('alice', [])['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame([50], array_column($out['messages'], 'id'));
	}

	/** @return void MailCard and attachment text cannot read a hidden source even with the required grant */
	public function testCardSourceAndAttachmentTextHideKnownAndMissingMessagesIdentically(): void {
		$w = $this->world;
		$w->allowed = ['mailbox:11:4'];
		$card = new MailCardSourceSteps($this->access(), $this->reading());
		$text = new MailAttachmentTools($w->app, $w->accounts, $w->messages, $w->apps, $this->createStub(ITempManager::class));
		foreach ([50, 60, 999999] as $id) {
			self::assertSame(MailMessages::messageNotFound(), $this->refusal(fn () => $card->read('alice', $id, '2', 100)));
			self::assertSame(MailMessages::messageNotFound(), $this->refusal(fn () => $text->call('mail_read_attachment', ['message_id' => $id, 'attachment_id' => '2'], 'alice')));
		}
		self::assertSame([], $w->app->imapCommands());
	}

	/** @return void the save preview may read metadata, but removing the source account stops the confirmed file write */
	public function testAttachmentSaveRechecksMailScopeBeforeFetchingOrCreatingAFile(): void {
		$w = $this->world;
		$w->grants->setGrant('alice', 'mail', 'save_attachments', true);
		$part = new FakeMimePart('application/octet-stream', 'source.bin', 'attachment');
		$w->app->withMessage(1, ['id' => 50, 'structure' => FakeMimePart::multipart('multipart/mixed', [new FakeMimePart('text/plain'), $part]),
			'attachmentContents' => ['2' => 'binary source']]);
		$files = $this->createMock(NewFileDestination::class);
		$files->method('inspect')->willReturn(['path' => '/saved.bin', 'folderId' => 1, 'requiresSharedConfirmation' => false, 'shared' => []]);
		$files->expects(self::never())->method('create');
		$replacement = $this->createMock(FileReplacement::class);
		$replacement->expects(self::never())->method('inspect');
		$replacement->expects(self::never())->method('replace');
		$save = new MailSaveContext($w->grants, $w->app, $w->apps, new MailMessageLocator($w->accounts, $w->messages),
			new MailSaveReader($w->app, new MailSavePreflight()), new MailSaveBudget($this->createStub(IConfig::class)), $files, $replacement);
		$args = ['message_id' => 50, 'attachment_id' => '2', 'path' => '/saved.bin'];
		self::assertSame(50, (new SaveAttachmentPreview($save))->plan($args, 'alice')['messageId']);
		self::assertNotContains('imap:attachment:2', $w->app->imapCommands());
		$w->app->journal->exchangeArray([]);
		$w->allowed = ['mailbox:11:4'];
		self::assertSame(MailMessages::messageNotFound(), $this->refusal(fn () => (new SaveAttachmentHandler($save))->handle($args + ['confirm' => true], 'alice')));
		self::assertSame([], $w->app->imapCommands());
	}

	/** @return MailMessageReading actual message work, never a mocked scoped result */
	private function reading(): MailMessageReading {
		$w = $this->world;
		return new MailMessageReading($w->app, $w->accounts, $w->messages, $w->timezones, $w->links);
	}

	/** @return ToolAccess registry admission remains cumulative with the resource scope */
	private function access(): ToolAccess {
		$w = $this->world;
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		return new ToolAccess($w->grants, $w->apps, $users, null, MailTestModule::capabilities($w->apps));
	}

	/** @param Closure $call actual entry point @return string public refusal */
	private function refusal(Closure $call): string {
		try { $call(); } catch (ToolFailure $e) { return $e->getMessage(); }
		self::fail('Hidden source was admitted');
	}
}
