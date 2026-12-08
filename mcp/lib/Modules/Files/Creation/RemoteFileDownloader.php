<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\CheckoutMessages;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCP\Http\Client\IClientService;

/**
 * Downloads the file a chat host attached to a conversation, from the temporary download_url the host put in the
 * tool arguments (the `openai/fileParams` shape, which hosts such as ChatGPT and Mistral fill in the same way).
 *
 * Clients in sandboxed environments cannot perform that HTTP transfer themselves, so the server does it once, here.
 * The fetch is bounded exactly like the upload link it replaces: same byte ceiling ({@see CheckoutService::maxBytes()}),
 * HTTPS only, no credentials in the URL, redirects refused, and Nextcloud's HTTP client refuses local and private
 * addresses, so the URL cannot be turned into SSRF against the instance or the internal network.
 */
final class RemoteFileDownloader {
	/** Seconds for the whole transfer of one file. */
	public const TIMEOUT_SECONDS = 60;
	/** Seconds for the TLS handshake and connection only. */
	public const CONNECT_TIMEOUT_SECONDS = 10;
	/** Bytes read per stream chunk. */
	private const CHUNK_BYTES = 65536;

	public function __construct(
		private IClientService $clientService,
		private \OCA\Mcp\Modules\Files\Checkout\CheckoutService $checkout,
	) {}

	/**
	 * @param array{download_url:string, file_id:string, mime_type?:string, file_name?:string} $file the file object the host sent
	 * @return string the file bytes, at most the upload limit long
	 * @throws ToolFailure when the URL is not acceptable, the download fails, or the body exceeds the upload limit
	 */
	public function fetch(array $file): string {
		$url = (string)$file['download_url'];
		if (!self::acceptable($url)) {
			throw new ToolFailure(CreationMessages::importSourceRefused());
		}
		$limit = $this->checkout->maxBytes();
		$stream = null;
		try {
			$response = $this->clientService->newClient()->get($url, [
				'allow_redirects' => false,
				'stream' => true,
				'timeout' => self::TIMEOUT_SECONDS,
				'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
				'headers' => ['Accept' => '*/*'],
			]);
			$stream = $response->getBody();
			$length = $response->getHeader('Content-Length');
			if ($response->getStatusCode() !== 200 || !is_resource($stream)) {
				throw new ToolFailure(CreationMessages::importFailed());
			}
			if ($length !== '' && (!ctype_digit($length) || (int)$length > $limit)) {
				throw new ToolFailure(CheckoutMessages::uploadTooLarge($limit));
			}
			return self::readLimited($stream, $limit);
		} catch (ToolFailure $e) {
			throw $e;
		} catch (\Throwable) {
			throw new ToolFailure(CreationMessages::importFailed());
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	/**
	 * Only a plain HTTPS URL is a trusted source: a scheme, a host, no userinfo, no fragment. Whether the host
	 * resolves to a public address is the HTTP client's SSRF guard, and redirects are never followed, so a
	 * redirect cannot move the fetch to a local address after the check.
	 *
	 * @param string $url the download_url as sent, never echoed back to the client
	 */
	public static function acceptable(string $url): bool {
		$parts = parse_url($url);
		return is_array($parts)
			&& ($parts['scheme'] ?? '') === 'https'
			&& isset($parts['host']) && $parts['host'] !== '' && !isset($parts['user']) && !isset($parts['pass'])
			&& !isset($parts['fragment']);
	}

	/**
	 * @param resource $stream response body stream
	 * @param int $limit byte ceiling
	 * @return string the body, at most $limit bytes
	 * @throws ToolFailure when the body is longer than the limit
	 */
	private static function readLimited($stream, int $limit): string {
		$bytes = '';
		while (!feof($stream)) {
			$chunk = fread($stream, self::CHUNK_BYTES);
			if ($chunk === false) {
				throw new ToolFailure(CreationMessages::importFailed());
			}
			$bytes .= $chunk;
			if (strlen($bytes) > $limit) {
				throw new ToolFailure(CheckoutMessages::uploadTooLarge($limit));
			}
		}
		return $bytes;
	}
}
