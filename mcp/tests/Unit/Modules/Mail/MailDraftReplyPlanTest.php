<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Attaching\MailDraftFiles;
use OCA\Mcp\Modules\Mail\Creation\{CreateDraftHandler, CreateDraftPreview, MailDraftAccount, MailDraftFolder, MailDraftHtml, MailDraftHtmlPurifier, MailDraftPlan, MailDraftReply, MailDraftRequest};
use OCA\Mcp\Modules\Mail\Integration\{MailAttachedDraftStore, MailBodyReader, MailDraftAttachmentReceipt, MailDraftStore, MailGateway, MailLocalAttachmentCopies, MailMessageGateway, MailVersionProfile, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\{MailMessageLocator, MailResourceScope};
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Modules\Mail\Presentation\{MailDraftMessages, MailDraftPlanRenderer, MailGuideNotes, MailMessages, MailReplyMessages};
use OCA\Mcp\Modules\Mail\Replying\MailReplySource;
use OCA\Mcp\Modules\Mail\Sending\MailSendAccount;
use OCA\Mcp\Modules\Mail\Writing\MailSaveBudget;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Unit\{InMemoryConfig, OAuth\Storage\InMemoryOAuthStore};
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, MailDraftFilesFixture};
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailDraftReplyPlanTest extends TestCase {
	private const ARGS = ['account_id' => 11, 'reply_to_message_id' => 50, 'body' => 'Reply text'];
	private const SUBJECT = "Budget\u{202E}\u{200B}";

	/** @return iterable<string,array{string}> Versions whose native draft path cannot be used. */
	public static function unsupportedVersions(): iterable {
		foreach (['5.12.5'] as $version) {
			yield $version => [$version];
		}
	}

	/** @return iterable<string,array{string}> Mail 6 releases whose native signatures match the profile. */
	public static function mail6Versions(): iterable {
		foreach (['6.0.0', '6.0.2', '6.1.0'] as $version) {
			yield $version => [$version];
		}
	}

	/** @param string $version Installed Mail version. @return void */
	#[DataProvider('mail6Versions')]
	public function testMail6RangeAdmitsThreadedDrafts(string $version): void {
		[$app, , $preview] = $this->fixture(version: $version);
		$plan = $preview->plan(self::ARGS, 'alice');
		self::assertSame(50, $plan['answers']['messageId']);
		self::assertContains('imap:envelope', $app->journal->getArrayCopy());
	}

	/** @param string $version Installed Mail version. @return void */
	#[DataProvider('unsupportedVersions')]
	public function testUnsupportedVersionRefusesBeforeImap(string $version): void {
		[$app, , $preview] = $this->fixture(version: $version);
		try {
			$preview->plan(self::ARGS, 'alice');
			self::fail('Unsupported profile accepted');
		} catch (ToolFailure $error) {
			self::assertSame(MailDraftMessages::threadUnsupported(), $error->getMessage());
		}
		self::assertNotContains('imap:envelope', $app->journal->getArrayCopy());
	}

	/** @return void Display escapes the original and exact subject remains at the native write boundary. */
	public function testRenderedPlanShowsOriginalAndExactSubjectIsSaved(): void {
		$store = $this->createMock(MailDraftStore::class);
		$store->expects(self::once())->method('create')->willReturnCallback(static function (string $uid, object $account, MailDraftRequest $draft): int {
			self::assertSame('Re: ' . self::SUBJECT, $draft->subject);
			self::assertSame('<m50@example.com>', $draft->thread['inReplyTo']);
			self::assertSame(['blind@example.com'], $draft->recipients['bcc']);
			return 7;
		});
		[$app, , $preview, $handler] = $this->fixture($store);
		$args = self::ARGS + ['reply_all' => true, 'bcc' => ['blind@example.com']];
		$plan = $preview->plan($args, 'alice');
		self::assertSame(['messageId' => 50, 'mailboxId' => 1, 'subject' => 'Budget�', 'from' => ['carol@example.com']], $plan['answers']);
		self::assertSame(['desk@example.com', 'team@example.com'], $plan['draft']['to']);
		self::assertSame(['copy@example.com'], $plan['draft']['cc']);
		self::assertSame(['blind@example.com'], $plan['draft']['bcc']);
		self::assertSame('Re: Budget�', $plan['draft']['subject']);
		self::assertStringNotContainsString('hidden@example.com', json_encode($plan, JSON_THROW_ON_ERROR));
		$text = (new MailDraftPlanRenderer())->render($plan);
		self::assertStringContainsString('Reply to the message **Budget�**', $text);
		self::assertStringContainsString('From: carol@example.com', $text);
		self::assertStringContainsString('To: desk@example.com, team@example.com', $text);
		self::assertContains('imap:envelope', $app->journal->getArrayCopy());
		self::assertNotContains('imap:body', $app->journal->getArrayCopy());
		$handler->handle($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
	}

	/** @return iterable<string,array{string}> Independent changes to the original identity. */
	public static function originalChanges(): iterable {
		yield 'Message-ID' => ['messageId'];
		yield 'UID' => ['uid'];
		yield 'UIDVALIDITY' => ['generation'];
	}

	/** @param string $field The only part of the original identity to change. @return void */
	#[DataProvider('originalChanges')]
	public function testChangingOnlyTheParentInvalidatesTheConfirmation(string $field): void {
		$store = $this->createMock(MailDraftStore::class);
		$store->expects(self::never())->method('create');
		[$app, , $preview, $handler] = $this->fixture($store);
		$plan = $preview->plan(self::ARGS, 'alice');
		self::assertSame(['desk@example.com'], $plan['draft']['to']);
		if ($field === 'generation') {
			$app->uidValidity['INBOX'] = '8';
			$token = FakeMailMessageApp::syncToken('8');
			foreach (['newToken', 'changedToken', 'vanishedToken'] as $key) {
				$app->folders[1][$key] = $token;
			}
		} elseif ($field === 'uid') {
			$app->messages[50]['uid'] = 71;
		} else {
			$app->messages[50]['messageId'] = '<new-parent@example.com>';
		}
		$this->expectException(PlanChanged::class);
		$handler->handle(self::ARGS + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
	}

	/** @return iterable<string,array{string}> Independent read and scope boundaries. */
	public static function parentRefusals(): iterable {
		yield 'read denied' => ['read'];
		yield 'different owned account' => ['account'];
		yield 'outside folder scope' => ['scope'];
	}

	/** @param string $refusal Admission boundary being exercised. @return void */
	#[DataProvider('parentRefusals')]
	public function testOriginalMustBeReadableAndInTheSameScopedAccount(string $refusal): void {
		[$app, $grants, $preview] = $this->fixture(restrict: $refusal === 'scope');
		$args = self::ARGS;
		if ($refusal === 'read') {
			$grants->setGrant('alice', 'mail', 'read', false);
		} elseif ($refusal === 'account') {
			$args['account_id'] = 22;
		}
		try {
			$preview->plan($args, 'alice');
			self::fail('The original bypassed admission');
		} catch (ToolFailure $error) {
			self::assertSame($refusal === 'read' ? MailReplyMessages::needsMessages() : MailMessages::messageNotFound(), $error->getMessage());
		}
		self::assertNotContains('imap:envelope', $app->journal->getArrayCopy());
	}

	/** @return void Both ambiguous inputs receive actionable refusals. */
	public function testReplyAllRequiresAnOriginalAndExplicitToIsRefused(): void {
		[, , $preview] = $this->fixture();
		foreach ([
			[['account_id' => 11, 'reply_all' => true], MailDraftMessages::replyAllNeedsOriginal()],
			[self::ARGS + ['to' => ['other@example.com']], MailDraftMessages::threadRecipients()],
		] as [$args, $expected]) {
			try {
				$preview->plan($args, 'alice');
				self::fail('Unexpected preview');
			} catch (ArgumentValidationException $error) {
				self::assertStringContainsString($expected, $error->clientMessage());
			}
		}
	}

	/** @return void HTML and Files metadata preserve the thread in a renewed plan. */
	public function testHtmlWithFilesRetainsThreadAndAttachmentIdentityInPlan(): void {
		$store = $this->createMock(MailDraftStore::class);
		$store->expects(self::never())->method('create');
		$source = $this->createMock(AttachmentFiles::class);
		$file = ['path' => '/reply.pdf', 'name' => 'reply.pdf', 'fileId' => 51, 'etag' => 'v1', 'size' => 3, 'mime' => 'application/pdf'];
		$source->expects(self::exactly(2))->method('inspect')->with('alice', ['/reply.pdf'])
			->willReturnOnConsecutiveCalls([$file], [array_replace($file, ['etag' => 'v2'])]);
		$source->expects(self::never())->method('contents');
		[, , $preview, $handler] = $this->fixture($store, filesSource: $source);
		$args = ['body' => '<p>Reply <strong>text</strong></p>', 'html' => true, 'attachments' => ['/reply.pdf']] + self::ARGS;
		$plan = $preview->plan($args, 'alice');
		self::assertSame(50, $plan['answers']['messageId']);
		self::assertSame('Re: Budget�', $plan['draft']['subject']);
		self::assertTrue($plan['draft']['html']);
		self::assertStringContainsString('<strong>text</strong>', $plan['draft']['body']);
		self::assertSame([$file], $plan['draft']['attachments']);
		try {
			$handler->handle($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
			self::fail('An updated attachment requires a new plan');
		} catch (PlanChanged $changed) {
			self::assertSame(50, $changed->plan['answers']['messageId']);
			self::assertSame('v2', $changed->plan['draft']['attachments'][0]['etag']);
		}
	}

	/** @return void Guide instructions distinguish the two actions. */
	public function testGuideDistinguishesReviewableDraftAndImmediateReply(): void {
		$notes = implode("\n", array_filter(MailGuideNotes::notes(), 'is_string'));
		self::assertStringContainsString('mail_create_draft with reply_to_message_id to prepare a reply for review', $notes);
		self::assertStringContainsString('mail_reply_message when the user asks to send a reply directly', $notes);
		self::assertStringNotContainsString('no reply reference', $notes);
		self::assertStringNotContainsString('encrypted, threaded', $notes);
	}

	/** @return array{FakeMailMessageApp,GrantPolicy,CreateDraftPreview,CreateDraftHandler} Native-shaped draft entry points. */
	private function fixture(?MailDraftStore $store = null, string $version = '6.0.1', bool $restrict = false, ?AttachmentFiles $filesSource = null): array {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		$app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')->withAccount(22, 'alice', 'Other', 'other@example.com');
		$app->profile = new MailVersionProfile($apps, static fn (): bool => true);
		$app->accountSettings[11] = ['drafts' => 2];
		$app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(11, ['id' => 2, 'name' => 'Drafts']);
		$app->withMessage(1, ['id' => 50, 'subject' => self::SUBJECT, 'from' => [['Carol', 'carol@example.com']],
			'replyTo' => [['Desk', 'desk@example.com']], 'to' => [['Alice', 'alice@example.com'], ['Team', 'team@example.com']],
			'cc' => [['Copy', 'copy@example.com']], 'bcc' => [['Hidden', 'hidden@example.com']]]);
		$config = (new InMemoryConfig())->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$policy->setGrant('alice', 'mail', 'read', true);
		$policy->setGrant('alice', 'mail', 'draft', true);
		$accounts = new MailGateway($app);
		$messages = new MailMessageGateway($app);
		if ($restrict) {
			$scope = $this->createStub(ScopeReader::class);
			$scope->method('inScope')->willReturn(false);
			$messages = new ScopedMailMessageGateway($messages, $accounts, new MailResourceScope($scope));
		}
		$source = new MailReplySource($policy, new MailMessageLocator($accounts, $messages), new MailSendAccount($accounts, $messages), new MailBodyReader($app));
		$reply = new MailDraftReply($app->versionProfile(), $source);
		$draftAccount = new MailDraftAccount($accounts, new MailDraftFolder($messages), $app->versionProfile());
		$policy->setGrant('alice', 'files', 'read', true);
		$files = $filesSource === null ? MailDraftFilesFixture::make($this, $app, $policy)
			: new MailDraftFiles($policy, $filesSource, new MailLocalAttachmentCopies($app), new MailSaveBudget($config), $apps);
		$plans = new MailDraftPlan(new PlanState($config), $policy, $files);
		$engine = $this->createStub(MailDraftHtmlPurifier::class);
		$engine->method('purify')->willReturnArgument(0);
		$html = new MailDraftHtml($engine);
		return [$app, $policy, new CreateDraftPreview($draftAccount, $plans, $apps, $html, $reply),
			new CreateDraftHandler($draftAccount, $plans, $store ?? new MailDraftStore($app), new MailLinks($this->createStub(IURLGenerator::class)),
				$apps, $html, new MailAttachedDraftStore($app, $files, new MailDraftAttachmentReceipt($app)), $reply)];
	}
}
