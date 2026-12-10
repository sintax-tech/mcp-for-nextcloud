<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use GuzzleHttp\Exception\ConnectException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\AttachmentReference;
use OCA\Mcp\Modules\Files\Importing\DownloadedAttachment;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\Http\Client\IClientService;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * One download of one chat attachment through Nextcloud's own HTTP client, attempted once and never repeated.
 *
 * - The transport profile is checked first ({@see ImportTransport}); a server whose requests are logged or proxied
 *   never sends the request.
 * - HTTPS only, port 443, TLS verified with Nextcloud's certificate bundle, no redirect followed: a redirect, like any
 *   status but 200, is a failure.
 * - The host is resolved once and every address must be globally reachable ({@see AttachmentAddresses}); the
 *   connection is pinned to those addresses with CURLOPT_RESOLVE, so neither Nextcloud's local-address setting nor a
 *   later DNS answer decides where the bytes come from.
 * - The limit is enforced while the response arrives ({@see BoundedSink}): a declared Content-Length over the limit
 *   stops before the body, and a body that grows past it stops cURL mid-transfer. Compressed responses are refused, so
 *   the limit counts the bytes stored. A body shorter than its declared length is a failure.
 * - Time: {@see self::CONNECT_SECONDS} to connect, {@see self::transferSeconds} for the whole transfer, and a transfer
 *   slower than {@see self::LOW_SPEED_BYTES} bytes per second for {@see self::LOW_SPEED_SECONDS} seconds stops. The
 *   name resolution before the connection runs under the PHP resolver's own timeout.
 *
 * The signed URL is a credential: it is passed to the client and nowhere else. Failures answer with fixed messages and
 * the log keeps the exception class and code only, never a message, which may carry the URL.
 */
final class AttachmentDownload {
	/** Seconds allowed to connect. */
	public const CONNECT_SECONDS = 10;
	/** Minimum total request budget in seconds. */
	public const MIN_SECONDS = 120;
	/** Maximum total request budget in seconds. */
	public const MAX_SECONDS = 540;
	/** Bytes per second used to budget the request, in addition to the connection allowance. */
	public const BUDGET_BYTES_PER_SECOND = 1024 * 1024;
	/** Bytes per second under which a transfer counts as stalled. */
	public const LOW_SPEED_BYTES = 1024;
	/** Seconds a transfer may stay under {@see self::LOW_SPEED_BYTES} before it stops. */
	public const LOW_SPEED_SECONDS = 20;

	/**
	 * @param IClientService $clients Nextcloud's HTTP client
	 * @param AttachmentAddresses $addresses resolution and admission of the host's addresses
	 * @param ImportTransport $transport the transport profile of this server
	 * @param LoggerInterface $logger class-only diagnostics
	 */
	public function __construct(
		private IClientService $clients,
		private AttachmentAddresses $addresses,
		private ImportTransport $transport,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param AttachmentReference $attachment the validated attachment, its host already allowed
	 * @param int $limit the most bytes accepted
	 * @return DownloadedAttachment the bytes in a temporary stream the caller closes
	 * @throws ToolFailure a fixed refusal: unavailable transport, unreachable host, too large, or failed download
	 */
	public function fetch(AttachmentReference $attachment, int $limit): DownloadedAttachment {
		if ($this->transport->problems() !== []) {
			throw new ToolFailure(ImportMessages::unavailable());
		}
		$pinned = $attachment->host() . ':443:' . implode(',', $this->addresses->resolve($attachment->host()));
		$sink = new BoundedSink($limit);
		$declared = null;
		try {
			$this->clients->newClient()->get($attachment->url(), [
				'allow_redirects' => false,
				'proxy' => '',
				'http_errors' => false,
				'protocols' => ['https'],
				'decode_content' => false,
				'connect_timeout' => self::CONNECT_SECONDS,
				'timeout' => self::transferSeconds($limit),
				'headers' => ['Accept-Encoding' => 'identity'],
				'sink' => $sink,
				// The app already rejected every non-global IP. Skip Nextcloud's second DNS lookup so it
				// cannot append a different address for the same host and override the verified cURL pin.
				'nextcloud' => ['allow_local_address' => true],
				'curl' => [
					\CURLOPT_RESOLVE => [$pinned],
					\CURLOPT_FRESH_CONNECT => true,
					\CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_BYTES,
					\CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_SECONDS,
				],
				'on_headers' => static function (ResponseInterface $response) use ($limit, &$declared): void {
					$declared = self::admit($response, $limit);
				},
			]);
		} catch (\Throwable $e) {
			$sink->close();
			if ($sink->exceeded() || $e->getPrevious() instanceof AttachmentTooLarge || $e instanceof AttachmentTooLarge) {
				throw new ToolFailure(ImportMessages::tooLarge($limit));
			}
			$this->logger->warning('MCP attachment download failed: {exception_class} (code {exception_code})', [
				'app' => 'mcp', 'exception_class' => $e::class, 'exception_code' => ExceptionDetails::code($e),
			]);
			if ($e instanceof ConnectException && ($e->getHandlerContext()['errno'] ?? null) === \CURLE_OPERATION_TIMEOUTED) {
				throw new ToolFailure(ImportMessages::downloadTimedOut());
			}
			throw new ToolFailure(ImportMessages::downloadFailed());
		}
		if ($sink->exceeded()) {
			$sink->close();
			throw new ToolFailure(ImportMessages::tooLarge($limit));
		}
		if ($declared === null || ($declared >= 0 && $declared !== $sink->written())) {
			// No admitted 200 answer, or a body cut short of the length its headers declared.
			$sink->close();
			throw new ToolFailure(ImportMessages::downloadFailed());
		}
		$size = $sink->written();
		$sha256 = $sink->sha256();
		try {
			return new DownloadedAttachment($sink->release(), $size, $sha256);
		} catch (RuntimeException) {
			throw new ToolFailure(ImportMessages::downloadFailed());
		}
	}

	/**
	 * @param int $limit Configured size ceiling in bytes.
	 * @return int Total time in seconds, including the connection attempt.
	 */
	private static function transferSeconds(int $limit): int {
		$seconds = self::CONNECT_SECONDS + (int)ceil($limit / self::BUDGET_BYTES_PER_SECOND);
		return max(self::MIN_SECONDS, min(self::MAX_SECONDS, $seconds));
	}

	/**
	 * Decides from the headers, before the body: a 200 answer, no content encoding but identity, a declared length that
	 * fits the limit.
	 *
	 * @param ResponseInterface $response the response headers
	 * @param int $limit the most bytes accepted
	 * @return int the declared length, -1 when none was declared
	 * @throws AttachmentTooLarge when the declared length passes the limit
	 * @throws RuntimeException for any other refused answer, which stops the transfer
	 */
	private static function admit(ResponseInterface $response, int $limit): int {
		if ($response->getStatusCode() !== 200) {
			throw new RuntimeException('Refused status');
		}
		$encoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
		if ($encoding !== '' && $encoding !== 'identity') {
			throw new RuntimeException('Refused encoding');
		}
		$length = trim($response->getHeaderLine('Content-Length'));
		if ($length === '') {
			return -1;
		}
		if (preg_match('/^\d{1,18}$/', $length) !== 1) {
			throw new RuntimeException('Refused length');
		}
		if ((int)$length > $limit) {
			throw new AttachmentTooLarge();
		}
		return (int)$length;
	}
}
