<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools\Validation;

use InvalidArgumentException;
use OCA\Mcp\L10n\Translator;
use Psr\Log\LoggerInterface;

/** Reports unusable host-supplied file inputs without disclosing their signed URLs. */
final class ChatAttachmentInput {
	/** Static validation messages only. */
	private function __construct() {
	}

	/**
	 * Preserve JSON-RPC invalid-argument errors and explain file-link failures in the published schema.
	 *
	 * @param InvalidArgumentException $error original validation failure
	 * @param array<string, mixed> $definition tool definition with its extension metadata
	 * @param array<string, mixed> $arguments unvalidated tool arguments
	 * @param LoggerInterface $logger administrator log
	 * @return InvalidArgumentException the refusal to pass back to the protocol
	 */
	public static function explain(InvalidArgumentException $error, array $definition, #[\SensitiveParameter] array $arguments, LoggerInterface $logger): InvalidArgumentException {
		if (!$error instanceof ArgumentValidationException) {
			return $error;
		}
		$field = $error->details()['field'];
		foreach ($definition['_meta']['openai/fileParams'] ?? [] as $key) {
			if ($field !== $key && !str_starts_with($field, $key . '.')) {
				continue;
			}
			$file = $arguments[$key] ?? null;
			$link = is_array($file) ? ($file['download_url'] ?? null) : null;
			if (!is_string($link) || $link === '') {
				$message = self::missingLink($logger);
			} elseif ($field === $key . '.download_url') {
				$host = parse_url($link, PHP_URL_HOST);
				$message = self::invalidLink($logger, is_string($host) ? strtolower($host) : null);
			} else {
				break;
			}
			return new ArgumentValidationException($message, $field, $message);
		}
		return $error;
	}

	/** @param LoggerInterface $logger administrator log
	 * @return string the refusal when ChatGPT did not supply a download link
	 */
	public static function missingLink(LoggerInterface $logger): string {
		self::warn($logger, 'missing_link');
		return Translator::t('ChatGPT did not provide the attachment download link. Attach the file again in this conversation and refresh the connector.');
	}

	/** @param LoggerInterface $logger administrator log
	 * @param string|null $host the parsed host, if available
	 * @return string the refusal of a malformed or non-HTTPS link
	 */
	public static function invalidLink(LoggerInterface $logger, ?string $host): string {
		self::warn($logger, 'invalid_link', $host);
		return Translator::t('The attachment link is malformed or does not use HTTPS. Nothing was downloaded or written.');
	}

	/** @param LoggerInterface $logger administrator log
	 * @param string $host a validated DNS host not on the allowlist
	 * @return string the refusal of the named host
	 */
	public static function refusedHost(LoggerInterface $logger, string $host): string {
		self::warn($logger, 'host_refused', $host);
		return Translator::t('The attachment host %s is not allowed. An administrator can allow this host in Settings. Nothing was written.', [$host]);
	}

	/** @param LoggerInterface $logger administrator log
	 * @param string $reason fixed refusal code
	 * @param string|null $host candidate whose syntax is checked before logging
	 * @return void one warning with no link, exception or argument context
	 */
	private static function warn(LoggerInterface $logger, string $reason, ?string $host = null): void {
		$context = ['app' => 'mcp', 'reason' => $reason];
		$message = 'MCP chat attachment refused: {reason}';
		if ($host !== null && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
			$context['host'] = $host;
			$message .= ' ({host})';
		}
		try {
			$logger->warning($message, $context);
		} catch (\Throwable) {
			// A logger failure must not replace the refusal.
		}
	}
}
