<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;

/** Decodes only message structures the existing Mail Outbox service can reconstruct without losing parts. */
final class MailDraftMime {
	/**
	 * @param string $raw Bounded native message source, fetched with PEEK.
	 * @param string $messageId Expected Message-ID from the envelope and cache.
	 * @return array{body:string, html:bool, plainAlternative:?string, attachments:list<array{name:string,mime:string,bytes:string}>}
	 * @throws ToolFailure When a source has headers or body parts that would be changed or omitted.
	 */
	public function decode(string $raw, string $messageId): array {
		[$header] = preg_split('/\r?\n\r?\n/', $raw, 2);
		$headers = \Horde_Mime_Headers::parseHeaders($header);
		$id = $headers->getHeader('Message-ID');
		if ($id === null || !MailBodyPreflight::sameMessage($messageId, (string)$id->value)) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		foreach (['In-Reply-To', 'References', 'Reply-To', 'Disposition-Notification-To'] as $name) {
			if ($headers->getHeader($name) !== null) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
		}
		$root = \Horde_Mime_Part::parseMessage($raw);
		$parts = $root->getType() === 'multipart/mixed' ? $root->getParts() : [$root];
		$body = array_shift($parts);
		if ($body === null || count($parts) > 20) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		$plainAlternative = null;
		if ($body->getType() === 'multipart/alternative') {
			$alternatives = array_values($body->getParts());
			if (count($alternatives) !== 2 || $alternatives[0]->getType() !== 'text/plain' || $alternatives[1]->getType() !== 'text/html') {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			$plainAlternative = self::text($alternatives[0]);
			$body = $alternatives[1];
		}
		$attachments = [];
		foreach ($parts as $part) {
			$name = $part->getName();
			$mime = $part->getType();
			if ($part->getDisposition() !== 'attachment' || $part->getContentId() !== null
				|| $part->getParts() !== [] || $mime === 'message/rfc822'
				|| !is_string($name) || $name === '' || strlen($name) > 255 || !mb_check_encoding($name, 'UTF-8')
				|| preg_match('~[\p{Cc}\\\\/]~u', $name) !== 0) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			$attachments[] = ['name' => $name, 'mime' => $mime, 'bytes' => $part->getContents()];
		}
		return [
			'body' => self::text($body),
			'html' => $body->getType() === 'text/html',
			'plainAlternative' => $plainAlternative,
			'attachments' => $attachments,
		];
	}
	/**
	 * @param object $part The native text or HTML MIME leaf.
	 * @return string The decoded body in the charset the native Outbox accepts.
	 */
	private static function text(object $part): string {
		if (!in_array($part->getType(), ['text/plain', 'text/html'], true)
			|| $part->getDisposition() === 'attachment' || $part->getContentId() !== null
			|| !in_array(strtolower($part->getCharset()), ['utf-8', 'us-ascii'], true)) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		$text = $part->getContents();
		if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")
			|| mb_strlen($text) > \OCA\Mcp\Modules\Mail\Creation\MailDraftRequest::MAX_BODY) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		return $text;
	}

}
