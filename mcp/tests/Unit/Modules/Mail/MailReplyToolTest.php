<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailBodyReader, MailGateway, MailMessageGateway, MailSendOutbox};
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailReplyMessages, MailReplyPlanRenderer, MailSendMessages};
use OCA\Mcp\Modules\Mail\Replying\{MailReplyPlan, MailReplySource, ReplyMessageHandler, ReplyMessagePreview};
use OCA\Mcp\Modules\Mail\Sending\MailSendAccount;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * mail_reply_message against a Mail app in memory. The plan reads the message answered and its envelope, never its
 * body, writes nothing and always warns about the native answered flag; the confirmed call reads everything again,
 * saves one outgoing message with the answered Message-ID and sends it once. Without the messages permission, for a
 * message of another user, without a usable Message-ID, after a change on the server or of the plan, nothing reaches
 * the Outbox, and an uncertain send is reported without a second attempt.
 */
final class MailReplyToolTest extends TestCase {
	/** The reply of most tests. */
	private const REPLY = ['message_id' => 50, 'body' => "Thanks, Carol.\n"];

	/** The app in memory. */
	private FakeMailMessageApp $app;

	/** The grants of alice. */
	private GrantPolicy $policy;

	/**
	 * Alice owns account 11 with INBOX (1) and Sent (4); message 50 in her INBOX is Carol's, with a Reply-To; bob owns
	 * account 22 with message 90.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')->withAccount(22, 'bob', 'Bob', 'bob@example.com');
		$this->app->accountSettings = [11 => ['sent' => 4], 22 => ['sent' => 9]];
		$this->app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(11, ['id' => 4, 'name' => 'Sent'])->withFolder(22, ['id' => 9, 'name' => 'Sent']);
		$this->app->withMessage(1, ['id' => 50, 'subject' => 'Budget', 'from' => [['Carol', 'carol@example.com']], 'replyTo' => [['Desk', 'desk@example.com']],
			'to' => [['Alice', 'alice@example.com'], ['Dave', 'dave@example.com']], 'cc' => [['Erin', 'erin@example.com']], 'bcc' => [['Hidden', 'hidden@example.com']]]);
		$this->app->withMessage(9, ['id' => 90]);
		$this->policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$this->policy->setGrant('alice', 'mail', 'read', true);
	}

	/**
	 * The plan reads the envelope, not the body, sends nothing and shows the exact reply with every note, the answered
	 * copies first.
	 *
	 * @return void
	 */
	public function testThePlanReadsTheEnvelopeAndSendsNothing(): void {
		$plan = $this->preview()->plan(self::REPLY + ['reply_all' => true], 'alice');
		$journal = $this->app->journal->getArrayCopy();
		self::assertContains('imap:envelope', $journal);
		self::assertNotContains('imap:body', $journal);
		self::assertSame([], $this->app->outbox);
		self::assertSame(['messageId' => 50, 'mailboxId' => 1, 'subject' => 'Budget'], $plan['answers']);
		self::assertSame(['to' => ['desk@example.com', 'dave@example.com'], 'cc' => ['erin@example.com'], 'bcc' => [], 'subject' => 'Re: Budget',
			'body' => self::REPLY['body']], $plan['mail']);
		self::assertSame([MailReplyMessages::answeredCopies(), MailReplyMessages::parentOnly(), MailReplyMessages::notQuoted(), MailSendMessages::mayLeave(),
			MailSendMessages::acceptedNotDelivered(), MailSendMessages::eachConfirmSends()], array_slice($plan['notes'], 0, 6));
		self::assertTrue($plan['untrustedMailData']);
		self::assertStringNotContainsString('hidden@example.com', (string)json_encode($plan));
		$rendered = (string)(new MailReplyPlanRenderer())->render($plan);
		foreach (['Reply to the message **Budget**', '**' . MailReplyMessages::answeredCopies(), '- To: desk@example.com, dave@example.com', '- Cc: erin@example.com'] as $shown) {
			self::assertStringContainsString($shown, $rendered);
		}
	}

	public function testReplyPlanMarksTheInheritedSubjectWithoutChangingWhatIsSent(): void {
		$subject = 'Budget' . \OCA\Mcp\Tests\Unit\Support\HiddenText::controls();
		$this->app->messages[50]['subject'] = $subject;
		$plan = $this->preview()->plan(self::REPLY, 'alice');
		self::assertSame('Budget�', $plan['answers']['subject']);
		self::assertSame('Re: Budget�', $plan['mail']['subject']);
		$this->handler()->handle(self::REPLY + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame('Re: ' . $subject, $this->app->outbox[0]['subject']);
	}

	/**
	 * The confirmed call sends once the planned reply, with the Message-ID of the message answered on the outgoing
	 * message, from the account that holds it.
	 *
	 * @return void
	 */
	public function testAConfirmedReplySendsOnceWithTheAnsweredMessageId(): void {
		$out = $this->confirm(self::REPLY);
		self::assertSame(['outbox:save', 'outbox:send'], array_values(array_filter($this->app->journal->getArrayCopy(), static fn (string $c): bool => str_starts_with($c, 'outbox:'))));
		self::assertCount(1, $this->app->outbox);
		self::assertSame(['accountId' => 11, 'subject' => 'Re: Budget', 'body' => self::REPLY['body'], 'to' => [['email' => 'desk@example.com', 'label' => 'desk@example.com']],
			'cc' => [], 'bcc' => [], 'inReplyToMessageId' => '<m50@example.com>'],
			array_intersect_key($this->app->outbox[0], array_flip(['accountId', 'subject', 'body', 'to', 'cc', 'bcc', 'inReplyToMessageId'])));
		self::assertSame([11, 50, 'sent'], [$out['accountId'], $out['answeredMessageId'], $out['outcome']]);
	}

	/**
	 * A Message-ID the Mail app stores with a quoted id-left and a literal id-right is sent exactly as stored.
	 *
	 * @return void
	 */
	public function testAQuotedMessageIdIsSentAsStored(): void {
		$this->app->messages[50]['messageId'] = '<"a b@c"@[IPv6:2001:db8::1]>';
		$this->confirm(self::REPLY);
		self::assertSame('<"a b@c"@[IPv6:2001:db8::1]>', $this->app->outbox[0]['inReplyToMessageId']);
	}

	/**
	 * A plan that no longer matches, a message changed on the server or an uncertain send never sends twice: the first
	 * two send nothing, the last sends once and says the outcome is unknown.
	 *
	 * @return void
	 */
	public function testChangesAndUncertainSendsAreNeverSentAgain(): void {
		$state = $this->preview()->plan(self::REPLY, 'alice')[PlanState::ARGUMENT];
		try {
			$this->handler()->handle(['body' => 'Other text.'] + self::REPLY + ['confirm' => true, PlanState::ARGUMENT => $state], 'alice');
			self::fail('a changed reply was sent');
		} catch (PlanChanged $changed) {
			self::assertSame(MailReplyMessages::planChanged(), $changed->plan['warnings'][0]['message']);
		}
		$this->app->messages[50]['serverMessageId'] = '<other@example.com>';
		$this->assertRefused(MailMessages::messageChanged(), self::REPLY + ['confirm' => true, PlanState::ARGUMENT => $state]);
		unset($this->app->messages[50]['serverMessageId']);
		self::assertSame([], $this->app->outbox);
		$this->app->sendOutcome = 'send';
		$this->assertRefused(MailSendMessages::uncertain(), self::REPLY + ['confirm' => true, PlanState::ARGUMENT => $state]);
		self::assertSame(1, count(array_filter($this->app->journal->getArrayCopy(), static fn (string $c): bool => $c === 'outbox:send')));
	}

	/**
	 * Without the messages permission, for another user's message, for a message without a usable Message-ID or without a
	 * plan_state, nothing is read from the server or sent.
	 *
	 * @return void
	 */
	public function testRefusalsReadNothingFromTheServerAndSendNothing(): void {
		$this->policy->setGrant('alice', 'mail', 'read', false);
		$this->assertRefused(MailReplyMessages::needsMessages(), self::REPLY);
		$this->policy->setGrant('alice', 'mail', 'read', true);
		$this->assertRefused(MailMessages::messageNotFound(), ['message_id' => 90] + self::REPLY);
		foreach ([null, '', "<a@example.com>\r\nBcc: spy@example.com", '<a b@example.com>', 'not-a-message-id', '<one@example.com><two@example.com>',
			'a@example.com', '<ab>', '<a@b@example.com>', '<a@example.com', '<<a@example.com>>', "\r\n<a@example.com>"] as $messageId) {
			$this->app->messages[50]['messageId'] = $messageId;
			$this->assertRefused(MailReplyMessages::noMessageId(), self::REPLY);
		}
		self::assertNotContains('imap:envelope', $this->app->journal->getArrayCopy());
		self::assertSame([], $this->app->outbox);
		$this->expectException(\InvalidArgumentException::class);
		$this->handler()->handle(self::REPLY + ['confirm' => true], 'alice');
	}

	/**
	 * A Reply-To with CR/LF around it on the server, or a Cc the user gave with CR/LF around it, is refused before the
	 * Outbox, never trimmed into a reply.
	 *
	 * @return void
	 */
	public function testCrLfAroundAnAddressIsRefusedBeforeTheOutbox(): void {
		$this->app->messages[50]['replyTo'] = [['Desk', "\r\ndesk@example.com\r\n"]];
		$this->assertRefused(MailReplyMessages::unusableAddress(), self::REPLY);
		$this->app->messages[50]['replyTo'] = [];
		try {
			$this->preview()->plan(self::REPLY + ['cc' => ["\r\nspy@example.com\r\n"]], 'alice');
			self::fail('a Cc with CR/LF around it was planned');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}
		self::assertSame([], $this->app->outbox);
	}

	/**
	 * @param string $message the expected refusal
	 * @param array<string, mixed> $arguments the call
	 * @return void
	 */
	private function assertRefused(string $message, array $arguments): void {
		try {
			isset($arguments['confirm']) ? $this->handler()->handle($arguments, 'alice') : $this->preview()->plan($arguments, 'alice');
			self::fail('accepted ' . $message);
		} catch (ToolFailure $e) {
			self::assertSame($message, $e->getMessage());
		}
	}

	/**
	 * @param array<string, mixed> $arguments the reply
	 * @return array<string, mixed> the decoded answer of the confirmed call with the plan's state
	 */
	private function confirm(array $arguments): array {
		$state = $this->preview()->plan($arguments, 'alice')[PlanState::ARGUMENT];
		$result = $this->handler()->handle($arguments + ['confirm' => true, PlanState::ARGUMENT => $state], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return ReplyMessagePreview the preview over the app in memory */
	private function preview(): ReplyMessagePreview {
		return new ReplyMessagePreview($this->source(), $this->plans());
	}

	/** @return ReplyMessageHandler the effect over the app in memory */
	private function handler(): ReplyMessageHandler {
		return new ReplyMessageHandler($this->source(), $this->plans(), new MailSendOutbox($this->app), $this->app);
	}

	/** @return MailReplySource the message answered, read from the app in memory */
	private function source(): MailReplySource {
		$accounts = new MailGateway($this->app);
		$messages = new MailMessageGateway($this->app);
		return new MailReplySource($this->policy, new MailMessageLocator($accounts, $messages), new MailSendAccount($accounts, $messages), new MailBodyReader($this->app));
	}

	/** @return MailReplyPlan the plans, with a stable instance secret and Mail 5.12.5 */
	private function plans(): MailReplyPlan {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('5.12.5');
		return new MailReplyPlan(new PlanState($config), $this->policy, $apps);
	}
}
