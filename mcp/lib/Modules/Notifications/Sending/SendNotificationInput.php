<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use InvalidArgumentException;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;

/**
 * Turns the arguments of notifications_send into a {@see NotificationDraft}, or refuses them.
 *
 * The text is plain: valid UTF-8, no control characters (the message keeps line breaks and tabs) and nothing that reads
 * as HTML markup. The subject is one line of 1 to {@see self::SUBJECT_MAX} characters, the message at most
 * {@see self::MESSAGE_MAX}; the link must be a URL of this instance ({@see InstanceLink}). Unknown arguments are refused.
 */
final class SendNotificationInput {
	/** Longest subject, in characters. */
	public const SUBJECT_MAX = 255;

	/** Longest message, in characters. */
	public const MESSAGE_MAX = 4000;

	/**
	 * @param InstanceLink $links the check of a link against this instance
	 */
	public function __construct(private InstanceLink $links) {
	}

	/**
	 * @param array<string,mixed> $arguments subject, optional message and link, and the confirm flag the registry injects
	 * @return NotificationDraft the validated notification
	 * @throws InvalidArgumentException with the client-safe refusal
	 */
	public function draft(array $arguments): NotificationDraft {
		if (array_diff(array_keys($arguments), ['subject', 'message', 'link', 'confirm']) !== []) {
			throw new InvalidArgumentException(SendingMessages::badSubject(self::SUBJECT_MAX));
		}
		$subject = $arguments['subject'] ?? null;
		if (!is_string($subject) || trim($subject) === '' || mb_strlen($subject, 'UTF-8') > self::SUBJECT_MAX) {
			throw new InvalidArgumentException(SendingMessages::badSubject(self::SUBJECT_MAX));
		}
		self::assertPlain($subject, false);
		$message = $arguments['message'] ?? null;
		if ($message !== null) {
			if (!is_string($message) || mb_strlen($message, 'UTF-8') > self::MESSAGE_MAX) {
				throw new InvalidArgumentException(SendingMessages::badMessage(self::MESSAGE_MAX));
			}
			self::assertPlain($message, true);
			$message = trim($message) === '' ? null : $message;
		}
		$link = $arguments['link'] ?? null;
		if ($link !== null && !is_string($link)) {
			throw new InvalidArgumentException(SendingMessages::foreignLink());
		}
		return new NotificationDraft(trim($subject), $message, $link === null || $link === '' ? null : $this->links->absolute($link));
	}

	/**
	 * Whether a stored text is still plain, for the notifier that shows it again.
	 *
	 * @param string $text subject or message
	 * @param bool $multiline whether line breaks and tabs are allowed
	 * @return bool true for valid UTF-8 without control characters or markup
	 */
	public static function isPlain(string $text, bool $multiline): bool {
		$controls = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u';
		return mb_check_encoding($text, 'UTF-8') && preg_match($controls, $text) === 0
			&& preg_match('/[\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 0
			&& preg_match('/<\s*[\/!?a-zA-Z]|&#?[a-zA-Z0-9]+;/', $text) === 0;
	}

	/**
	 * @param string $text subject or message
	 * @param bool $multiline whether line breaks and tabs are allowed
	 * @throws InvalidArgumentException when the text is not plain
	 */
	private static function assertPlain(string $text, bool $multiline): void {
		if (!self::isPlain($text, $multiline)) {
			throw new InvalidArgumentException($multiline ? SendingMessages::notPlainText() : (str_contains($text, "\n") || str_contains($text, "\r")
				? SendingMessages::badSubject(self::SUBJECT_MAX) : SendingMessages::notPlainText()));
		}
	}
}
