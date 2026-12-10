<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;

/**
 * The `file` argument of the attachment tools, in the shape ChatGPT sends for `openai/fileParams`: `download_url` and
 * `file_id`, with `mime_type` and `file_name` when it knows them.
 *
 * The URL is a short-lived credential. It is admitted only as `https://<allowed host>/...` with no user information,
 * no port but 443, no fragment and no whitespace or control character, and it is kept private: no getter of the plan
 * reads it, {@see self::url()} is called only by the download, and a dump of the object shows it redacted. Every
 * refusal is one fixed message that names neither the URL nor its host.
 */
final class AttachmentReference {
	/** Longest URL admitted, in bytes. */
	public const MAX_URL_BYTES = 8192;
	/** Longest file name shown in a plan, in characters. */
	public const MAX_NAME_CHARS = 255;

	/**
	 * @param string $url the signed download URL
	 * @param string $host its exact host, lower case, allowed by the administrator
	 * @param string|null $mimeType the media type the client declared, when it is a plain type/subtype
	 * @param string|null $fileName the name the client declared, cleaned for display
	 */
	private function __construct(
		#[\SensitiveParameter] private string $url,
		private string $host,
		private ?string $mimeType,
		private ?string $fileName,
	) {
	}

	/**
	 * @param array<string, mixed> $file the validated `file` argument
	 * @param list<string> $hosts the exact hosts the administrator allows
	 * @return self the admitted attachment
	 * @throws ToolFailure the same refusal for a malformed URL and for an origin outside the allowed hosts
	 */
	public static function parse(#[\SensitiveParameter] array $file, array $hosts): self {
		$url = $file['download_url'] ?? null;
		if (!is_string($url) || $url === '' || strlen($url) > self::MAX_URL_BYTES || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
			throw new ToolFailure(ImportMessages::originRefused());
		}
		$parts = parse_url($url);
		$host = is_array($parts) && isset($parts['host']) ? strtolower((string)$parts['host']) : '';
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443) || !in_array($host, $hosts, true)
			|| !str_starts_with(strtolower($url), 'https://' . $host . (isset($parts['port']) ? ':443' : '') . '/')) {
			throw new ToolFailure(ImportMessages::originRefused());
		}
		return new self($url, $host, self::cleanType($file['mime_type'] ?? null), self::cleanName($file['file_name'] ?? null));
	}

	/** @return string the signed URL, for the download only */
	public function url(): string {
		return $this->url;
	}

	/** @return string the exact host the download comes from */
	public function host(): string {
		return $this->host;
	}

	/** @return string|null the declared media type, null when none or not a plain type/subtype */
	public function mimeType(): ?string {
		return $this->mimeType;
	}

	/** @return string|null the declared file name as plain text, null when none */
	public function fileName(): ?string {
		return $this->fileName;
	}

	/** @return array<string, mixed> what a dump shows: everything but the URL */
	public function __debugInfo(): array {
		return ['url' => '[redacted]', 'host' => $this->host, 'mimeType' => $this->mimeType, 'fileName' => $this->fileName];
	}

	/**
	 * @param mixed $value the declared media type
	 * @return string|null a lower-case type/subtype, or null
	 */
	private static function cleanType(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$type = strtolower(trim(explode(';', $value, 2)[0]));
		return preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]{0,63}/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$~', $type) === 1 ? $type : null;
	}

	/**
	 * @param mixed $value the declared file name
	 * @return string|null its last path segment without control or bidirectional characters, cut to the display limit
	 */
	private static function cleanName(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$name = (string)preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub($value, 'UTF-8'));
		$name = trim(basename(str_replace('\\', '/', $name)));
		return $name === '' ? null : mb_substr($name, 0, self::MAX_NAME_CHARS);
	}
}
