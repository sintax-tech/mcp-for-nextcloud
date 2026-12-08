<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;
use OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages;

/**
 * What the user asked of a reply: the message answered, whether to answer all, the addresses added to Cc and Bcc, the
 * subject when it replaces "Re:" and the original one, and the text. Each value given is checked as a new message checks
 * it ({@see MailDraftRequest}): plain addresses, a subject without control characters, a text without NUL; an address
 * with a blank or control character at either end, which a new message trims, is refused here instead.
 */
final class MailReplyRequest {
	/**
	 * @param int $messageId the cached message answered
	 * @param bool $replyAll whether the other recipients of that message are answered too
	 * @param list<string> $cc addresses added to Cc
	 * @param list<string> $bcc addresses added to Bcc
	 * @param string|null $subject the subject given, or null for "Re:" and the original one
	 * @param string $body the text, plain text
	 */
	private function __construct(
		public readonly int $messageId,
		public readonly bool $replyAll,
		public readonly array $cc,
		public readonly array $bcc,
		public readonly ?string $subject,
		public readonly string $body,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments arguments validated against the schema
	 * @return self the request
	 * @throws ArgumentValidationException for an address that is not one plain address, a subject with a control character
	 *     or a text with NUL
	 */
	public static function from(array $arguments): self {
		\OCA\Mcp\Modules\Mail\Attaching\MailFileArguments::refuseDelivery($arguments);
		foreach (['cc', 'bcc'] as $field) {
			foreach ((array)($arguments[$field] ?? []) as $address) {
				// A new message trims its addresses; a reply refuses a blank or control character at either end instead.
				if (!is_string($address) || $address !== trim($address)) {
					throw new ArgumentValidationException('Invalid argument: ' . $field, $field, MailDraftMessages::invalidAddress($field));
				}
			}
		}
		$checked = MailDraftRequest::from(['cc' => $arguments['cc'] ?? [], 'bcc' => $arguments['bcc'] ?? [],
			'subject' => $arguments['subject'] ?? '', 'body' => $arguments['body'] ?? '']);
		return new self((int)$arguments['message_id'], ($arguments['reply_all'] ?? false) === true, $checked->recipients['cc'],
			$checked->recipients['bcc'], array_key_exists('subject', $arguments) ? $checked->subject : null, $checked->body);
	}
}
