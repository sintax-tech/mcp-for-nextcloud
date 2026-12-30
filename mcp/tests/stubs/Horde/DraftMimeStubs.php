<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (!class_exists('Horde_Mime_Headers')) {
	/** Minimal header reader for the plain RFC822 draft fixtures. Thread parsing belongs to the real MailDraftMime. */
	final class Horde_Mime_Headers {
		/** @param string $header Raw fixture header block. */
		private function __construct(private string $header) {}

		/** @param string $header Raw fixture header block. @return self Native-shaped header collection. */
		public static function parseHeaders(string $header): self {
			return new self($header);
		}

		/** @param string $name Header sought. @return object|null Header value when present. */
		public function getHeader(string $name): ?object {
			if (preg_match('/^' . preg_quote($name, '/') . ':[ \t]*([^\r\n]+)/im', $this->header, $match) !== 1) {
				return null;
			}
			return (object)['value' => $match[1]];
		}
	}
}

if (!class_exists('Horde_Mime_Part')) {
	/** Only the plain UTF-8 leaf used by the draft source tests. */
	final class Horde_Mime_Part {
		/** @param string $body Fixture text. */
		private function __construct(private string $body) {}

		/** @param string $raw RFC822 fixture. @return self Plain-text part. */
		public static function parseMessage(string $raw): self {
			return new self(preg_split('/\r?\n\r?\n/', $raw, 2)[1]);
		}

		/** @return string The plain-text fixture's type. */
		public function getType(): string { return 'text/plain'; }
		/** @return null The body has no disposition. */
		public function getDisposition(): ?string { return null; }
		/** @return null The body has no Content-ID. */
		public function getContentId(): ?string { return null; }
		/** @return string The fixture charset. */
		public function getCharset(): string { return 'utf-8'; }
		/** @return string Native body contents. */
		public function getContents(): string { return $this->body; }
	}
}
