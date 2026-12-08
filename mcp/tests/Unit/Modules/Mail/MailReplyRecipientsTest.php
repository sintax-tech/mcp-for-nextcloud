<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Modules\Mail\Replying\MailReplyRecipients;
use OCA\Mcp\Modules\Mail\Replying\MailReplyRequest;
use PHPUnit\Framework\TestCase;

/**
 * The reply worked out from the message answered: Reply-To before the sender, the recipients of an own message, the
 * other recipients only with reply_all, never the original Bcc or this account, each address once, then what the user
 * added; "Re:" once; and a refusal, never a repair, for an address or subject the reply cannot use or nobody to send to.
 */
final class MailReplyRecipientsTest extends TestCase {
	/** The account the reply is sent from. */
	private const OWN = 'alice@example.com';

	/**
	 * @param array<string, mixed> $original fields of the message answered that differ from the default
	 * @param array<string, mixed> $arguments arguments of the call besides message_id and body
	 * @return array{to: list<string>, cc: list<string>, bcc: list<string>, subject: string}
	 */
	private static function reply(array $original = [], array $arguments = []): array {
		$reply = MailReplyRecipients::of($original + ['from' => ['carol@example.com'], 'replyTo' => [], 'to' => [self::OWN, 'dave@example.com'],
			'cc' => ['erin@example.com'], 'subject' => 'Budget'], self::OWN, MailReplyRequest::from($arguments + ['message_id' => 50, 'body' => 'Fine.']));
		return $reply->recipients + ['subject' => $reply->subject];
	}

	/**
	 * Only the sender is answered by default, with "Re:" added once; Reply-To wins over the sender.
	 *
	 * @return void
	 */
	public function testTheSenderOrTheReplyToIsAnswered(): void {
		self::assertSame(['to' => ['carol@example.com'], 'cc' => [], 'bcc' => [], 'subject' => 'Re: Budget'], self::reply());
		self::assertSame(['bob@example.com'], self::reply(['replyTo' => ['bob@example.com']])['to']);
		self::assertSame('RE: Budget', self::reply(['subject' => 'RE: Budget'])['subject']);
		self::assertSame('Your words', self::reply([], ['subject' => 'Your words'])['subject']);
	}

	/**
	 * Reply-all adds the other To recipients and the Cc, without this account, without the original Bcc, each once
	 * (without case); the user's Cc and Bcc follow, without repeating an address already there.
	 *
	 * @return void
	 */
	public function testReplyAllAndTheAddedRecipients(): void {
		$all = self::reply(['to' => ['ALICE@example.com', 'dave@example.com', 'Carol@Example.com']], ['reply_all' => true]);
		self::assertSame(['to' => ['carol@example.com', 'dave@example.com'], 'cc' => ['erin@example.com'], 'bcc' => []], array_diff_key($all, ['subject' => 1]));
		$added = self::reply([], ['reply_all' => true, 'cc' => ['erin@example.com', 'frank@example.com'], 'bcc' => ['gina@example.com']]);
		self::assertSame(['erin@example.com', 'frank@example.com'], $added['cc']);
		self::assertSame(['gina@example.com'], $added['bcc']);
	}

	/**
	 * What the user adds never brings back this account (without case) or an address already in To or Cc, and a Bcc is
	 * never also one of the Cc the user added; the order given is kept.
	 *
	 * @return void
	 */
	public function testAddedRecipientsNeverRepeatAnAddressOrThisAccount(): void {
		$added = self::reply([], ['cc' => ['ALICE@example.com', 'Carol@example.com', 'frank@example.com', 'FRANK@example.com'],
			'bcc' => ['alice@example.com', 'carol@example.com', 'frank@example.com', 'gina@example.com', 'Gina@example.com']]);
		self::assertSame(['to' => ['carol@example.com'], 'cc' => ['frank@example.com'], 'bcc' => ['gina@example.com']], array_diff_key($added, ['subject' => 1]));
		$all = self::reply([], ['reply_all' => true, 'cc' => ['dave@example.com'], 'bcc' => ['ERIN@example.com', 'dave@example.com', 'alice@example.com']]);
		self::assertSame(['to' => ['carol@example.com', 'dave@example.com'], 'cc' => ['erin@example.com'], 'bcc' => []], array_diff_key($all, ['subject' => 1]));
	}

	/**
	 * A message of this account itself, such as one in Sent, is answered to the people it was sent to.
	 *
	 * @return void
	 */
	public function testAnOwnMessageIsAnsweredToItsRecipients(): void {
		self::assertSame(['dave@example.com'], self::reply(['from' => [self::OWN]])['to']);
		self::assertSame(['dave@example.com'], self::reply(['from' => ['carol@example.com'], 'replyTo' => [self::OWN]])['to']);
	}

	/**
	 * An address or subject of the message the reply cannot carry is refused, never repaired or dropped; nobody to send to
	 * is refused unless the user adds someone.
	 *
	 * @return void
	 */
	public function testWhatTheReplyCannotUseIsRefused(): void {
		foreach ([['replyTo' => ["bob@example.com\r\nBcc: spy@example.com"]], ['from' => ['']], ['from' => ['Bob <bob@example.com>']],
			['replyTo' => ["\r\ndesk@example.com\r\n"]], ['from' => ["carol@example.com\n"]], ['from' => [" carol@example.com"]]] as $original) {
			self::assertRefused(MailReplyMessages::unusableAddress(), $original);
		}
		self::assertRefused(MailReplyMessages::unusableAddress(), ['to' => ['dave@example.com', "x\ny@example.com"]], ['reply_all' => true]);
		self::assertRefused(MailReplyMessages::unusableAddress(), ['cc' => ["\terin@example.com"]], ['reply_all' => true]);
		self::assertRefused(MailReplyMessages::unusableSubject(), ['subject' => "Budget\r\nBcc: spy@example.com"]);
		self::assertSame('Fixed', self::reply(['subject' => "Budget\r\nBcc: spy@example.com"], ['subject' => 'Fixed'])['subject']);
		self::assertRefused(MailReplyMessages::nobodyToAnswer(), ['from' => [self::OWN], 'to' => [self::OWN]]);
		self::assertSame(['frank@example.com'], self::reply(['from' => [self::OWN], 'to' => [self::OWN]], ['cc' => ['frank@example.com']])['cc']);
	}

	/**
	 * What the user gives is checked as for a new message, and an address with a blank or control character at either
	 * end, which a new message would trim, is refused instead.
	 *
	 * @return void
	 */
	public function testTheUsersValuesAreCheckedAsForANewMessage(): void {
		foreach ([['cc' => ['Bob <bob@example.com>']], ['bcc' => ["a@example.com\r\nTo: b@example.com"]], ['subject' => "x\ny"], ['body' => "a\0b"],
			['cc' => ["\r\nspy@example.com\r\n"]], ['cc' => ["spy@example.com\r\n"]], ['bcc' => ["\nspy@example.com"]], ['bcc' => [' spy@example.com ']]] as $arguments) {
			try {
				self::reply([], $arguments);
				self::fail('accepted ' . json_encode($arguments));
			} catch (ArgumentValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	/**
	 * @param string $message the expected refusal
	 * @param array<string, mixed> $original fields of the message answered
	 * @param array<string, mixed> $arguments arguments of the call
	 * @return void
	 */
	private static function assertRefused(string $message, array $original, array $arguments = []): void {
		try {
			self::reply($original, $arguments);
			self::fail('accepted ' . json_encode($original));
		} catch (ToolFailure $e) {
			self::assertSame($message, $e->getMessage());
		}
	}
}
