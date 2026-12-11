<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\AttachmentReference;
use OCA\Mcp\Modules\Files\Integration\AttachmentAddresses;
use OCA\Mcp\Modules\Files\Integration\AttachmentDownload;
use OCA\Mcp\Modules\Files\Integration\ImportTransport;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

/**
 * One download through Nextcloud's client, with a double that behaves as Guzzle's cURL handler does: the headers reach
 * `on_headers` before the body (an exception there stops the transfer), and each chunk goes to the `sink`, a short
 * write stopping the transfer with a write error. The limit holds while receiving, redirects and other statuses fail,
 * the connection is pinned to the verified addresses, and the signed link never reaches an error or the log.
 */
final class AttachmentDownloadTest extends TestCase {
	/** Marker of the signed link's credential. */
	private const SECRET = 'sig=SECRET-MARKER-456';
	/** @var array<string, mixed> options the client received */
	private array $options = [];
	/** @var int chunks the server sent before the transfer stopped */
	private int $sent = 0;
	/** @var list<string> every log line */
	private array $logs = [];
	/** @var array<string, mixed> system configuration */
	private array $system = [];
	private int $requests = 0;

	/** @return void a complete 200 body arrives whole, with its size and SHA-256, in a rewound stream */
	public function testCompleteDownload(): void {
		$downloaded = $this->download(200, ['Content-Length' => '11'], ['hello ', 'world'], 100);
		self::assertSame(11, $downloaded->size);
		self::assertSame(hash('sha256', 'hello world'), $downloaded->sha256);
		self::assertSame('hello world', stream_get_contents($downloaded->stream()));
		$downloaded->close();
		self::assertFalse($this->options['allow_redirects']);
		self::assertSame('', $this->options['proxy'], 'environment proxies must not resolve the origin');
		self::assertSame(['https'], $this->options['protocols']);
		self::assertFalse($this->options['decode_content']);
		self::assertSame('identity', $this->options['headers']['Accept-Encoding']);
		self::assertSame(['files.oaiusercontent.com:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'], $this->options['curl'][\CURLOPT_RESOLVE]);
		self::assertSame(120, $this->options['timeout']);
		self::assertSame(AttachmentDownload::CONNECT_SECONDS, $this->options['connect_timeout']);
		self::assertSame(AttachmentDownload::LOW_SPEED_SECONDS, $this->options['curl'][\CURLOPT_LOW_SPEED_TIME]);
		self::assertTrue($this->options['nextcloud']['allow_local_address'], 'Nextcloud must keep the app-validated DNS pin');
		self::assertTrue($this->options['curl'][\CURLOPT_FRESH_CONNECT]);
		self::assertSame(1, $this->requests);
	}

	/** @return void the configured size ceiling determines the request budget */
	public function testTransferBudgetGrowsWithConfiguredCeiling(): void {
		$this->download(200, [], ['x'], 512 * 1024 * 1024)->close();
		self::assertSame(522, $this->options['timeout']);
	}

	/** @return void a body without a declared length is bounded by what arrives */
	public function testUndeclaredLengthIsAccepted(): void {
		$downloaded = $this->download(200, [], ['abc'], 100);
		self::assertSame(3, $downloaded->size);
		$downloaded->close();
	}

	/** @return void a declared length over the limit stops before the first body byte */
	public function testDeclaredLengthOverTheLimitStopsBeforeTheBody(): void {
		$this->assertRefused(ImportMessages::tooLarge(10), fn () => $this->download(200, ['Content-Length' => '11'], ['01234567890'], 10));
		self::assertSame(0, $this->sent);
	}

	/** @return void a body that grows past the limit, whatever the headers said, stops mid-transfer */
	public function testBodyPastTheLimitStopsWhileReceiving(): void {
		$chunks = array_fill(0, 100, str_repeat('x', 4));
		$this->assertRefused(ImportMessages::tooLarge(10), fn () => $this->download(200, [], $chunks, 10));
		self::assertSame(3, $this->sent, 'the transfer stops at the chunk that passes the limit');
		$this->assertRefused(ImportMessages::tooLarge(10), fn () => $this->download(200, ['Content-Length' => '8'], $chunks, 10));
	}

	/** @return void a redirect, an error status, a compressed body and a truncated body all fail without bytes */
	public function testRefusedAnswers(): void {
		$failed = ImportMessages::downloadFailed();
		$this->assertRefused($failed, fn () => $this->download(302, ['Location' => 'https://example.com/'], ['x'], 100));
		$this->assertRefused($failed, fn () => $this->download(403, [], ['denied'], 100));
		$this->assertRefused($failed, fn () => $this->download(200, ['Content-Encoding' => 'gzip'], ['x'], 100));
		$this->assertRefused($failed, fn () => $this->download(200, ['Content-Length' => '10'], ['12345'], 100));
		$this->assertRefused($failed, fn () => $this->download(200, ['Content-Length' => '1e3'], ['1'], 100));
		self::assertSame(0, $this->sent, 'no refused answer delivered a body chunk');
	}

	/** @return void a proxy, the event log or the profiler stop before any request */
	public function testUnsafeTransportSendsNothing(): void {
		foreach (['proxy' => 'proxy.local:3128', 'diagnostics.logging' => true, 'profiler' => true] as $key => $value) {
			$this->system = [$key => $value];
			$this->requests = 0;
			$this->assertRefused(ImportMessages::unavailable(), fn () => $this->download(200, [], ['x'], 100));
			self::assertSame(0, $this->requests, $key);
		}
	}

	/** @return void a host with a local address is refused before the request */
	public function testLocalAddressSendsNothing(): void {
		$this->assertRefused(ImportMessages::unreachable(), fn () => $this->download(200, [], ['x'], 100, ['10.0.0.1']));
		self::assertSame(0, $this->requests);
	}

	/** @return void a transport failure is the fixed refusal, and the log keeps the class only, never the link */
	public function testTransportFailureNeverLeaksTheLink(): void {
		$this->assertRefused(ImportMessages::downloadFailed(), fn () => $this->download(0, [], [], 100));
		self::assertNotSame([], $this->logs);
		foreach ($this->logs as $line) {
			self::assertStringNotContainsString(self::SECRET, $line);
			self::assertStringNotContainsString('oaiusercontent', $line);
		}
	}

	/**
	 * @param string $message the expected refusal
	 * @param callable $call the download
	 * @return void the refusal is exactly that message and never contains the link
	 */
	private function assertRefused(string $message, callable $call): void {
		try {
			$call()->close();
			self::fail('The download succeeded');
		} catch (ToolFailure $e) {
			self::assertSame($message, $e->getMessage());
			self::assertStringNotContainsString(self::SECRET, $e->getMessage() . $e->getTraceAsString());
		}
	}

	/**
	 * @param int $status status the server answers; 0 makes the transport fail
	 * @param array<string, string> $headers response headers
	 * @param list<string> $chunks body chunks the server sends
	 * @param int $limit limit of the download
	 * @param list<string> $addresses what the host resolves to
	 * @return \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment the result
	 */
	private function download(int $status, array $headers, array $chunks, int $limit, array $addresses = ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']): \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment {
		$this->sent = 0;
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options) use ($status, $headers, $chunks): IResponse {
			$this->requests++;
			$this->options = $options;
			if ($status === 0) {
				throw new \RuntimeException('cURL error 7: failed to connect to ' . $url);
			}
			$response = $this->createMock(ResponseInterface::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getHeaderLine')->willReturnCallback(static fn (string $name): string => $headers[$name] ?? '');
			try {
				$options['on_headers']($response);
			} catch (\Throwable $e) {
				throw new \RuntimeException('An error was encountered during the on_headers event for ' . $url, 0, $e);
			}
			foreach ($chunks as $chunk) {
				$this->sent++;
				if ($options['sink']->write($chunk) !== strlen($chunk)) {
					throw new \RuntimeException('cURL error 23: Failure writing output to destination for ' . $url);
				}
			}
			return $this->createMock(IResponse::class);
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default = ''): string => (string)($this->system[$key] ?? $default));
		$config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default = ''): mixed => $this->system[$key] ?? $default);
		$logger = new class($this->logs) extends AbstractLogger {
			public function __construct(private array &$lines) {
			}
			public function log($level, string|\Stringable $message, array $context = []): void {
				$this->lines[] = $message . ' ' . json_encode($context);
			}
		};
		$download = new AttachmentDownload($clients, new AttachmentAddresses(static fn (string $host): array => $addresses), new ImportTransport($config), $logger);
		$attachment = AttachmentReference::parse(['download_url' => 'https://files.oaiusercontent.com/file-1?' . self::SECRET, 'file_id' => 'file-1'], ['files.oaiusercontent.com'], new \Psr\Log\NullLogger());
		return $download->fetch($attachment, $limit);
	}
}
