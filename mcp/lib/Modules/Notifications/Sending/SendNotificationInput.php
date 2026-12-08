<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use InvalidArgumentException;

/** Strict subject/message/link parser, also checked when the tool is called without schema validation. */
final class SendNotificationInput {
	/** Longest subject, in characters after no trimming is applied. */
	public const MAX_SUBJECT = 255;
	/** Longest message body, in characters; newlines and tabs are allowed, other control characters are not. */
	public const MAX_MESSAGE = 1000;
	/** Longest link, in characters; it must be an absolute http or https URL without whitespace. */
	public const MAX_LINK = 2048;

	/**
	 * @param array<string,mixed> $arguments subject and optional message and link, plus the injected confirm flag
	 * @return array{subject:string,message:string,link:string} normalized send payload; empty message and link stay empty
	 * @throws InvalidArgumentException when a key is unknown or a value violates its bound
	 */
	public function parse(array $arguments): array {
		if (array_diff(array_keys($arguments), ['subject', 'message', 'link', 'confirm']) !== []) {
			throw new InvalidArgumentException();
		}
		$subject = $arguments['subject'] ?? null;
		if (!is_string($subject) || $subject === '' || mb_strlen($subject) > self::MAX_SUBJECT || preg_match('/\p{Cc}/u', $subject) === 1) {
			throw new InvalidArgumentException();
		}
		$message = $arguments['message'] ?? '';
		if (!is_string($message) || mb_strlen($message) > self::MAX_MESSAGE
			|| preg_match('/\p{Cc}/u', str_replace(["\n", "\r", "\t"], '', $message)) === 1) {
			throw new InvalidArgumentException();
		}
		$link = $arguments['link'] ?? '';
		if (!is_string($link) || ($link !== '' && (mb_strlen($link) > self::MAX_LINK || preg_match('/[\s\p{Cc}]/u', $link) === 1
			|| preg_match('#^https?://#i', $link) !== 1))) {
			throw new InvalidArgumentException();
		}
		return ['subject' => $subject, 'message' => $message, 'link' => $link];
	}
}
