<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use Closure;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Creation\MailDraftTools;
use OCA\Mcp\Modules\Mail\Editing\MailFlagTools;
use OCA\Mcp\Modules\Mail\Integration\{MailBodyReader, MailSendOutbox};
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Moving\MailMoveTools;
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailMoveMessages};
use OCA\Mcp\Modules\Mail\Replying\{MailReplyPlan, MailReplySource, ReplyMessageHandler, ReplyMessagePreview};
use OCA\Mcp\Modules\Mail\Sending\{MailSendAccount, MailSendTools};
use OCA\Mcp\Tests\Unit\Tools\Mail\MailDraftFilesFixture;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageFlaggedEvent.php';
require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageDeletedEvent.php';

/** Write work resolves the account scope again at confirmation, before any native effect or server read. */
final class MailScopedWritingTest extends TestCase {
	/** Scope and native state shared by preview and effect. */
	private MailScopeWorld $world;

	/** @return void all effects use the same two scoped boundaries */
	protected function setUp(): void { $this->world = new MailScopeWorld($this); }

	/** @return iterable<string, array{string}> each independently confirmed Mail write path except the Files save */
	public static function writes(): iterable {
		foreach (['draft', 'send', 'reply', 'flags', 'move'] as $kind) { yield $kind => [$kind]; }
	}

	/** @return void a hidden own resource is refused just like a missing one, before preview can disclose it */
	#[DataProvider('writes')]
	public function testHiddenAndMissingPreviewTargetsHaveTheSameRefusal(string $kind): void {
		[$preview] = $this->work($kind);
		foreach ([22, 999999] as $accountId) {
			$args = $this->arguments($kind, $accountId, $accountId === 22 ? 60 : 999999);
			self::assertSame(in_array($kind, ['draft', 'send'], true) ? MailMessages::accountNotFound() : MailMessages::messageNotFound(), $this->refusal(fn () => $preview($args)));
		}
		self::assertSame([], $this->world->app->imapCommands());
		$this->assertNoEffects();
	}

	/** @return void an approved plan gives no continuing authority after the account is removed in the next operation */
	#[DataProvider('writes')]
	public function testScopeRevokedBetweenPreviewAndEffectStopsBeforeNativeWork(string $kind): void {
		[$preview, $effect] = $this->work($kind);
		$args = $this->arguments($kind, 11, 50);
		$plan = $preview($args);
		$this->world->app->journal->exchangeArray([]);
		$this->world->allowed = [];
		self::assertSame(in_array($kind, ['draft', 'send'], true) ? MailMessages::accountNotFound() : MailMessages::messageNotFound(),
			$this->refusal(fn () => $effect($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]])));
		self::assertSame([], $this->world->app->imapCommands(), 'no body, envelope, flags, MOVE or SMTP after revocation');
		$this->assertNoEffects();
	}

	/** @return void a destination in a hidden account is refused without disclosing the cross-account distinction */
	public function testMoveChecksTheDestinationBeforeDisclosingItsAccount(): void {
		[$preview] = $this->work('move');
		foreach ([2, 999999] as $box) {
			self::assertSame(MailMoveMessages::folderNotFound(), $this->refusal(fn () => $preview(['message_id' => 50, 'mailbox_id' => $box])));
		}
		self::assertSame([], $this->world->app->imapCommands());
		$this->assertNoEffects();
	}

	/** @return void MA-56 Files inspection/copies are unreachable when the target account has left the scope */
	public function testAttachedDraftChecksAccountScopeBeforeReadingOrCopyingFiles(): void {
		[$preview, $effect] = $this->work('draft');
		$this->world->grants->setGrant('alice', 'mail', 'attach_files', true);
		$this->world->allowed = [];
		$args = $this->arguments('draft', 11, 50) + ['attachments' => ['/source.txt']];
		// The fixture's Files source throws on ANY inspection/content call, so reaching it cannot look like this refusal.
		self::assertSame(MailMessages::accountNotFound(), $this->refusal(fn () => $preview($args)));
		self::assertSame(MailMessages::accountNotFound(), $this->refusal(fn () => $effect($args + ['confirm' => true, PlanState::ARGUMENT => str_repeat('a', 64)])));
		self::assertSame([], $this->world->app->imapCommands());
		$this->assertNoEffects();
	}

	/** @return void restricting a different own account does not prevent a legitimate send, draft or reply */
	#[DataProvider('writes')]
	public function testSelectedAccountCanStillCompleteTheNativeEffect(string $kind): void {
		[$preview, $effect] = $this->work($kind);
		$args = $this->arguments($kind, 11, 50);
		$plan = $preview($args);
		$result = $effect($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]);
		self::assertArrayNotHasKey('isError', $result);
		$app = $this->world->app;
		match ($kind) {
			'draft' => self::assertCount(1, $app->drafts),
			'send', 'reply' => self::assertCount(1, $app->outbox),
			'flags' => self::assertContains('imap:store:+\\seen', $app->imapCommands()),
			'move' => self::assertCount(1, $app->moved),
		};
	}

	/** @return void exact source and persistence folders suffice without admitting the whole account */
	#[DataProvider('writes')]
	public function testMailboxOnlySelectionSupportsEachWriteAndRevalidatesItsDestination(string $kind): void {
		$w = $this->world;
		$w->allowed = match ($kind) {
			'draft' => ['mailbox:11:5'],
			'send' => ['mailbox:11:4'],
			'reply', 'move' => ['mailbox:11:1', 'mailbox:11:4'],
			'flags' => ['mailbox:11:1'],
		};
		[$preview, $effect] = $this->work($kind);
		$args = $this->arguments($kind, 11, 50);
		$plan = $preview($args);
		self::assertNotEmpty($plan[PlanState::ARGUMENT]);
		// Keep the account resolvable as context while revoking the actual source or persistence folder.
		$w->allowed = $kind === 'flags' ? ['mailbox:11:4'] : ['mailbox:11:1'];
		$w->app->journal->exchangeArray([]);
		try { $effect($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]); self::fail('Revoked mailbox write succeeded'); }
		catch (ToolFailure) { $this->assertNoEffects(); }
	}

	/** @return void each exact persistence folder can reach its native write once; context never implies siblings */
	#[DataProvider('writes')]
	public function testMailboxOnlySelectionCanCompleteItsApprovedWrite(string $kind): void {
		$this->world->allowed = ['mailbox:11:1', 'mailbox:11:4', 'mailbox:11:5'];
		[$preview, $effect] = $this->work($kind);
		$args = $this->arguments($kind, 11, 50);
		$plan = $preview($args);
		$result = $effect($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]);
		self::assertArrayNotHasKey('isError', $result);
		match ($kind) {
			'draft' => self::assertCount(1, $this->world->app->drafts),
			'send', 'reply' => self::assertCount(1, $this->world->app->outbox),
			'flags' => self::assertContains('imap:store:+\\seen', $this->world->app->imapCommands()),
			'move' => self::assertCount(1, $this->world->app->moved),
		};
	}

	/** @param string $kind write path @return array{Closure,Closure} actual preview and effect closures */
	private function work(string $kind): array {
		$w = $this->world;
		if ($kind === 'reply') {
			$source = new MailReplySource($w->grants, new MailMessageLocator($w->accounts, $w->messages),
				new MailSendAccount($w->accounts, $w->messages), new MailBodyReader($w->app));
			$plans = new MailReplyPlan($w->states, $w->grants, $w->apps);
			return [fn (array $args): array => (new ReplyMessagePreview($source, $plans))->plan($args, 'alice'),
				fn (array $args): array => (new ReplyMessageHandler($source, $plans, new MailSendOutbox($w->app), $w->app))->handle($args, 'alice')];
		}
		$events = $this->createStub(IEventDispatcher::class);
		$tool = match ($kind) {
			'draft' => new MailDraftTools($w->app, $w->accounts, $w->messages, $w->links, $w->states, $w->grants, $w->apps,
				MailDraftFilesFixture::make($this, $w->app, $w->grants)),
			'send' => new MailSendTools($w->app, $w->accounts, $w->messages, $w->states, $w->grants, $w->apps),
			'flags' => new MailFlagTools($w->app, $w->accounts, $w->messages, $w->timezones, $w->links, $w->states, $w->grants, $events),
			'move' => new MailMoveTools($w->app, $w->accounts, $w->messages, $w->timezones, $w->links, $w->states, $w->grants, $events),
		};
		$name = match ($kind) { 'draft' => 'mail_create_draft', 'send' => 'mail_send_message', 'flags' => 'mail_set_flags', 'move' => 'mail_move_message' };
		return [fn (array $args): array => $tool->preview($name, $args, 'alice'), fn (array $args): array => $tool->call($name, $args, 'alice')];
	}

	/** @param string $kind write path @param int $account account id @param int $message message id @return array<string,mixed> validated arguments */
	private function arguments(string $kind, int $account, int $message): array {
		return match ($kind) {
			'draft', 'send' => ['account_id' => $account, 'to' => ['carol@example.com'], 'subject' => 'Scope proof', 'body' => 'Hello'],
			'reply' => ['message_id' => $message, 'body' => 'Hello'],
			'flags' => ['message_id' => $message, 'seen' => true],
			'move' => ['message_id' => $message, 'mailbox_id' => 4],
		};
	}

	/** @param Closure $call actual preview/effect @return string public refusal */
	private function refusal(Closure $call): string {
		try { $call(); } catch (ToolFailure $e) { return $e->getMessage(); }
		self::fail('Scoped write unexpectedly succeeded');
	}

	/** @return void no persistence, outgoing attempt or server mutation occurred */
	private function assertNoEffects(): void {
		$app = $this->world->app;
		self::assertSame([], $app->drafts);
		self::assertSame([], $app->outbox);
		self::assertSame([], $app->moved);
		self::assertSame([], array_values(array_filter($app->imapCommands(), static fn (string $call): bool => str_starts_with($call, 'imap:store:'))));
	}
}
