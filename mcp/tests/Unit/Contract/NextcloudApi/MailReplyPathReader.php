<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use UnexpectedValueException;

/**
 * Reads, from the sources of one Mail release, how it answers an email in its thread, for generate-mail-reply-path.php.
 * What it checks, and how strictly:
 * - token for token, the whole method (MailReplyForms): the replied flag handler, findByMessageId(), the Outbox save
 *   and send, IMAPMessage::getReplyTo();
 * - token for token, the decisive statements of the methods that differ between releases (MailReplyDecisions): in
 *   OutboxController::create() every statement that names the Message-ID, the recipients or the attachments, and in
 *   MailTransmission::sendMessage() every statement that names the Message-ID or a thread header, with the header
 *   container built before them, never reassigned and handed to the send;
 * - by presence, the rest: the LocalMessage column, the serialized messageId, the Reply-To argument and parameter
 *   positions, the legacy draft save, the interface fragments.
 * A release that does not match is refused, so the generator stops before the fixture is written; statements outside
 * those named here are not compared.
 */
final class MailReplyPathReader {
	/** Files of the release this reader needs, relative to the archive root. */
	public const FILES = [
		'controller' => 'mail/lib/Controller/OutboxController.php',
		'local' => 'mail/lib/Db/LocalMessage.php',
		'outbox' => 'mail/lib/Service/OutboxService.php',
		'transmission' => 'mail/lib/Service/MailTransmission.php',
		'mapper' => 'mail/lib/Db/MessageMapper.php',
		'handler' => 'mail/lib/Send/FlagRepliedMessageHandler.php',
		'message' => 'mail/lib/Db/Message.php',
		'fetcher' => 'mail/lib/IMAP/ImapMessageFetcher.php',
		'imap' => 'mail/lib/Model/IMAPMessage.php',
	];
	/** What the Mail interface sends as inReplyToMessageId, with the recipients it sends next to it, in its bundled sources. */
	public const UI = [
		'inReplyToMessageId: this.inReplyToMessageId ?? (this.replyTo ? this.replyTo.messageId : undefined)',
		'to: this.selectTo,\n\t\t\t\tcc: this.selectCc,\n\t\t\t\tbcc: this.selectBcc,',
	];

	/** Static reader only. */
	private function __construct() {
	}

	/**
	 * @param array<string, string> $sources the content of each of {@see self::FILES}, by key
	 * @param string $interface the source maps of the Mail interface (mail/js/*.js.map), concatenated
	 * @return array<string, mixed> the reply path of the release
	 * @throws UnexpectedValueException when any part is not the recorded one
	 */
	public static function read(array $sources, string $interface): array {
		foreach (array_keys(self::FILES) as $key) {
			if (!isset($sources[$key])) {
				throw new UnexpectedValueException("missing source $key");
			}
		}
		foreach (self::UI as $fragment) {
			self::check(str_contains($interface, $fragment), 'the Mail interface no longer sends ' . strtok($fragment, ':'));
		}
		return [
			'thread' => self::thread($sources),
			'limits' => self::limits($sources),
			'replyTo' => self::replyTo($sources),
			'flagReplied' => self::flagReplied($sources),
		];
	}

	/**
	 * How the answered message is named and what the sent message carries of it.
	 *
	 * @param array<string, string> $sources the sources by key
	 * @return array<string, mixed> the thread facts
	 * @throws UnexpectedValueException when they differ
	 */
	private static function thread(array $sources): array {
		$create = PhpCanon::method($sources['controller'], 'create');
		self::check(str_contains($create, '? string $inReplyToMessageId = null ,'), 'OutboxController::create() takes no ?string inReplyToMessageId');
		MailReplyDecisions::create($create);
		self::check(preg_match('/^\s*protected \$inReplyToMessageId;$/m', $sources['local']) === 1
			&& preg_match('/@method void setInReplyToMessageId\(\?string \$\w+\)/', $sources['local']) === 1, 'LocalMessage has no nullable inReplyToMessageId column');
		self::check(str_contains(PhpCanon::method($sources['message'], 'jsonSerialize'), "'messageId' => \$this -> getMessageId ( ) ,"), 'Db\\Message does not serialize its messageId');
		MailReplyDecisions::send(PhpCanon::method($sources['transmission'], 'sendMessage'));
		return ['parameter' => 'inReplyToMessageId', 'interfaceValue' => 'messageId of the answered Db\\Message', 'headers' => ['References', 'In-Reply-To'], 'ancestors' => false];
	}

	/**
	 * What a reply does not do by itself, and the two steps of the Outbox, apart from the legacy draft save. create()
	 * itself is checked with the thread ({@see MailReplyDecisions::create()}).
	 *
	 * @param array<string, string> $sources the sources by key
	 * @return array<string, mixed> the limits
	 * @throws UnexpectedValueException when they differ
	 */
	private static function limits(array $sources): array {
		MailReplyForms::require(PhpCanon::method($sources['outbox'], 'saveMessage'), MailReplyForms::OUTBOX_SAVE, 'OutboxService::saveMessage()');
		MailReplyForms::require(PhpCanon::method($sources['outbox'], 'sendMessage'), MailReplyForms::OUTBOX_SEND, 'OutboxService::sendMessage()');
		$draft = PhpCanon::method($sources['transmission'], 'saveDraft');
		self::check(str_starts_with($draft, 'public function saveDraft ( NewMessageData $message ,') && stripos($draft, 'inreplyto') === false,
			'MailTransmission::saveDraft() is no longer the NewMessageData path without a reply');
		return ['recipients' => 'explicit', 'attachments' => 'explicit', 'quote' => false, 'save' => 'OutboxService::saveMessage', 'send' => 'OutboxService::sendMessage',
			'legacyDraft' => 'MailTransmission::saveDraft(NewMessageData) has no reply'];
	}

	/**
	 * Where the Reply-To of a received message comes from: the IMAP envelope, not the cache.
	 *
	 * @param array<string, string> $sources the sources by key
	 * @return array<string, string> the Reply-To facts
	 * @throws UnexpectedValueException when they differ
	 */
	private static function replyTo(array $sources): array {
		$arguments = PhpCanon::arguments($sources['fetcher'], 'new IMAPMessage');
		$given = array_keys($arguments, 'AddressList :: fromHorde ( $envelope -> reply_to )', true);
		$parameters = PhpCanon::arguments(PhpCanon::method($sources['imap'], '__construct'), 'function __construct');
		$declared = array_keys(array_filter($parameters, static fn (string $parameter): bool => str_ends_with($parameter, '$replyTo')));
		self::check(count($given) === 1 && $declared === $given, 'ImapMessageFetcher no longer builds IMAPMessage with the envelope Reply-To');
		MailReplyForms::require(PhpCanon::method($sources['imap'], 'getReplyTo'), MailReplyForms::REPLY_TO, 'IMAPMessage::getReplyTo()');
		self::check(preg_match('/\breplyTo\b|reply_to|\bgetReplyTo\b/', $sources['message']) !== 1, 'Db\\Message now keeps a Reply-To');
		return ['source' => 'ImapMessageFetcher: AddressList::fromHorde($envelope->reply_to)', 'read' => 'IMAPMessage::getReplyTo()', 'cache' => 'none in Db\\Message'];
	}

	/**
	 * What the send chain does to the other copies of the answered message.
	 *
	 * @param array<string, string> $sources the sources by key
	 * @return array<string, mixed> the facts of FlagRepliedMessageHandler
	 * @throws UnexpectedValueException when they differ
	 */
	private static function flagReplied(array $sources): array {
		MailReplyForms::require(PhpCanon::method($sources['mapper'], 'findByMessageId'), MailReplyForms::FINDER, 'MessageMapper::findByMessageId()');
		$client = MailReplyForms::clientOf(PhpCanon::method($sources['handler'], 'process'));
		return [
			'after' => 'STATUS_PROCESSED',
			'copies' => 'MessageMapper::findByMessageId(account, Message-ID): cached messages of the account, any folder',
			'skipped' => ['readOnly' => MailReplyForms::READ_ONLY, 'specialUse' => ['sent', 'drafts']],
			'flag' => 'FLAG_ANSWERED',
			'cache' => 'flagAnswered updated',
			'failure' => 'logged per copy, next copy tried',
			'client' => $client,
		];
	}

	/**
	 * @param bool $holds the condition
	 * @param string $failure what differs
	 * @return void
	 * @throws UnexpectedValueException when the condition does not hold
	 */
	private static function check(bool $holds, string $failure): void {
		if (!$holds) {
			throw new UnexpectedValueException($failure);
		}
	}
}
