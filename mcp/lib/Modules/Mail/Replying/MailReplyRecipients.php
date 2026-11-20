<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Modules\Mail\Sending\MailSendRequest;

/**
 * The message a reply sends, worked out from the message answered the way the Mail app's reply does, as plain data:
 * - To: the Reply-To of the message, or its sender when it has none; when those are only this account (a message of
 *   its own, such as one in Sent), the recipients it was sent to;
 * - with reply_all, also its other To recipients, and its Cc in Cc;
 * - never its Bcc, never this account's own address, each address once (compared without case);
 * - then the Cc and Bcc the user added, without this account's address or an address already in To or Cc (and, for
 *   Bcc, already in the Cc the user added), in the order given;
 * - the subject "Re:" and the original one, unless it already starts with "Re:" or the user gave one.
 * Every address taken from the message must be one plain address and its subject one line: a reply never repairs or
 * drops what it cannot use, it refuses.
 */
final class MailReplyRecipients {
	/** Static derivation only. */
	private function __construct() {
	}

	/**
	 * @param array{from: list<string>, replyTo: list<string>, to: list<string>, cc: list<string>, subject: string} $original
	 *     the addresses and subject of the message answered
	 * @param string $own the address of the account the reply is sent from
	 * @param MailReplyRequest $request what the user asked
	 * @return MailSendRequest the reply as the Outbox takes it
	 * @throws ToolFailure when an address or the subject of the message cannot be used, or nobody would receive it
	 * @throws ArgumentValidationException for a value the user gave that a message cannot carry
	 */
	public static function of(array $original, string $own, MailReplyRequest $request): MailSendRequest {
		$mine = static fn (string $address): bool => strcasecmp($address, $own) === 0;
		$answered = $original['replyTo'] !== [] ? $original['replyTo'] : $original['from'];
		if (array_filter($answered, static fn (string $address): bool => !$mine($address)) === []) {
			$answered = $original['to'];
		}
		$to = self::without($answered, [$own]);
		$cc = [];
		if ($request->replyAll) {
			$to = self::without([...$to, ...self::without($original['to'], [$own])], []);
			$cc = self::without($original['cc'], [$own, ...$to]);
		}
		self::usable(['to' => $to, 'cc' => $cc]);
		$cc = [...$cc, ...self::without($request->cc, [$own, ...$to, ...$cc])];
		$bcc = self::without($request->bcc, [$own, ...$to, ...$cc]);
		if ($to === [] && $cc === [] && $bcc === []) {
			throw new ToolFailure(MailReplyMessages::nobodyToAnswer());
		}
		$subject = $request->subject ?? self::subject($original['subject']);
		return MailSendRequest::from(['to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $subject, 'body' => $request->body]);
	}

	/**
	 * @param string $original the subject of the message answered
	 * @return string "Re:" and that subject, or that subject when it already starts with "Re:"
	 * @throws ToolFailure when the subject is not one line a message can carry
	 */
	private static function subject(string $original): string {
		$subject = preg_match('/^\s*re\s*:/i', $original) === 1 ? $original : 'Re: ' . $original;
		try {
			MailDraftRequest::from(['subject' => $subject]);
		} catch (ArgumentValidationException) {
			throw new ToolFailure(MailReplyMessages::unusableSubject());
		}
		return $subject;
	}

	/**
	 * @param array{to: list<string>, cc: list<string>} $recipients the addresses taken from the message answered, as the
	 *     Mail app holds them
	 * @return void
	 * @throws ToolFailure when one of them is not one plain address, or carries a blank or control character at either
	 *     end, which a new message would trim but a reply never repairs
	 */
	private static function usable(array $recipients): void {
		foreach ([...$recipients['to'], ...$recipients['cc']] as $address) {
			if ($address !== trim($address)) {
				throw new ToolFailure(MailReplyMessages::unusableAddress());
			}
		}
		try {
			MailDraftRequest::from($recipients);
		} catch (ArgumentValidationException) {
			throw new ToolFailure(MailReplyMessages::unusableAddress());
		}
	}

	/**
	 * @param list<string> $addresses addresses in order
	 * @param list<string> $excluded addresses left out
	 * @return list<string> each address once, in order, without the excluded ones, compared without case
	 */
	private static function without(array $addresses, array $excluded): array {
		$seen = array_flip(array_map('strtolower', $excluded));
		$kept = [];
		foreach ($addresses as $address) {
			if (!isset($seen[strtolower($address)])) {
				$seen[strtolower($address)] = true;
				$kept[] = $address;
			}
		}
		return $kept;
	}
}
