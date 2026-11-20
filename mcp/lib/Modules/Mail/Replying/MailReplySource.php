<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailBodyReader;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\MailModule;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Modules\Mail\Sending\MailSendAccount;

/**
 * The message a reply answers, read again on every call and never written: the user's own cached message, its folder
 * and account, that account's Sent folder and sender, the Message-ID the reply refers to, and the addresses and
 * subject the reply is worked out from. The Reply-To is read from the message's envelope on the server
 * ({@see MailBodyReader::envelope()}), which also checks that the cache still names that message; the cache holds no
 * Reply-To. Nothing of the body is read.
 */
final class MailReplySource {
	/**
	 * @param GrantPolicy $grants the messages permission a reply also needs
	 * @param MailMessageLocator $locator the user's own message, folder and account
	 * @param MailSendAccount $accounts the account's Sent folder and sender, as for a new message
	 * @param MailBodyReader $reader the envelope of the message on the server
	 */
	public function __construct(
		private GrantPolicy $grants,
		private MailMessageLocator $locator,
		private MailSendAccount $accounts,
		private MailBodyReader $reader,
	) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param int $messageId the cached message answered
	 * @return array{found: array{message: object, mailbox: object, account: object}, from: array{account: object, sent: object, senderName: string, senderAddress: string}, inReplyTo: string, original: array{from: list<string>, replyTo: list<string>, to: list<string>, cc: list<string>, subject: string}}
	 *     the message, the account it is answered from, the Message-ID the reply refers to and what the reply is
	 *     worked out from
	 * @throws ToolFailure without the messages permission, when the message is not the user's, names no usable
	 *     Message-ID, changed on the server or cannot be read, or its account has no Sent folder
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function read(string $userId, int $messageId): array {
		if (!$this->grants->granted($userId, MailModule::MODULE, 'messages')) {
			throw new ToolFailure(MailReplyMessages::needsMessages());
		}
		$found = $this->locator->locate($userId, $messageId);
		$message = $found['message'];
		$inReplyTo = (string)($message->getMessageId() ?? '');
		if (!self::oneMessageId($inReplyTo)) {
			throw new ToolFailure(MailReplyMessages::noMessageId());
		}
		$from = $this->accounts->resolve($userId, (int)$found['account']->getId());
		$envelope = $this->reader->envelope($userId, $found['account'], $found['mailbox'], $message);
		return ['found' => $found, 'from' => $from, 'inReplyTo' => $inReplyTo, 'original' => [
			'from' => self::emails($message->getFrom()),
			'replyTo' => self::emails($envelope->getReplyTo()),
			'to' => self::emails($message->getTo()),
			'cc' => self::emails($message->getCc()),
			'subject' => (string)($message->getSubject() ?? ''),
		]];
	}

	/**
	 * Whether the stored Message-ID is exactly one msg-id a reply can name as it is. The Mail app goes into In-Reply-To
	 * and References with this value unchanged, and stores it as Horde_Mail_Rfc822_Identification gives it in every
	 * pinned release: one `<id-left@id-right>`. Nothing is extracted from a longer value or rewritten: a value without
	 * the brackets or the `@`, with a second id, a bracket, a blank or a control character inside, is refused.
	 *
	 * @param string $id the Message-ID of the cached message
	 * @return bool true for one usable msg-id of at most 998 characters
	 */
	public static function oneMessageId(string $id): bool {
		return strlen($id) <= 998 && preg_match('/^<[^<>@\s\p{Cc}]+@[^<>@\s\p{Cc}]+>$/uD', $id) === 1;
	}

	/**
	 * @param object $list OCA\Mail\AddressList
	 * @return list<string> the address of each entry exactly as the Mail app holds it, '' for an entry without one; no
	 *     reply repairs it: {@see MailReplyRecipients} refuses an address it cannot carry as it is
	 */
	private static function emails(object $list): array {
		$emails = [];
		foreach ($list->iterate() as $address) {
			$emails[] = (string)($address->getEmail() ?? '');
		}
		return $emails;
	}
}
