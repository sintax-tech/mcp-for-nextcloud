<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Presentation\MailBodyLinks;
use OCA\Mcp\Modules\Mail\Presentation\MailBodyText;

/** Selects the body parts of the already-read native Mail message. */
final class MailMessageBody {
	/** Static projection only. */
	private function __construct() {
	}

	/**
	 * @param object $message OCA\Mail\Model\IMAPMessage, with its MIME parts already read
	 * @param object $cached OCA\Mail\Db\Message, whose id is used by Mail's HTML sanitizer on the legacy path
	 * @param int $maxChars requested body length
	 * @param bool $links whether to prefer HTML and project the sender's original destinations
	 * @param bool $chatApps whether to include the card's display text
	 * @return array{array<string,mixed>,array<string,mixed>|null} model body and optional display projection
	 */
	public static function project(object $message, object $cached, int $maxChars, bool $links, bool $chatApps): array {
		$plain = (string)$message->getPlainBody();
		$plainEmpty = trim($plain) === '';
		$hasHtml = ($links || $plainEmpty) && ($message->jsonSerialize()['hasHtmlBody'] ?? false) === true;
		if ($links && $hasHtml) {
			// Only an initialized public field qualifies. getHtmlBody() can rewrite the original destinations.
			$raw = get_object_vars($message)['htmlMessage'] ?? null;
			if (is_string($raw) && trim($raw) !== '') {
				$projection = MailBodyLinks::project($raw, $maxChars, $chatApps);
				if ($projection !== null) {
					return $projection;
				}
			}
		}

		$html = $plainEmpty && $hasHtml ? (string)$message->getHtmlBody((int)$cached->getId()) : null;
		[$body, $card] = $chatApps
			? MailBodyText::withCard($plain, $html, $maxChars)
			: [MailBodyText::from($plain, $html, $maxChars), null];
		if ($links) {
			$body += MailBodyLinks::emptyLinks($hasHtml);
			if ($card !== null) {
				$card['links'] = [];
			}
		}
		return [$body, $card];
	}
}
