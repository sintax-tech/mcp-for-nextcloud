<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\AttachmentReference;
use OCA\Mcp\Modules\Files\Integration\{AttachmentAddresses, AttachmentDownload, BoundedSink, ImportTransport};
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCP\Http\Client\{IClient, IClientService, IResponse};
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

/** Runs the same wire cases in the supported PHP partition and with Nextcloud's client in the integration cells. */
abstract class AttachmentTlsTestCase extends TestCase {
	private const PIN = '93.184.216.34';

	/** @return IResponse The answer from the concrete HTTP client over TLS. */
	abstract protected function request(string $url, array $options): IResponse;

	public function testPinnedDownloadVerifiesTheBody(): void {
		[$error, $written, $body, $size, $sha] = $this->transfer('complete');
		self::assertNull($error);
		self::assertSame(strlen(AttachmentTlsOrigin::BYTES), $written);
		self::assertSame($written, $size);
		self::assertSame(AttachmentTlsOrigin::BYTES, $body);
		self::assertSame(hash('sha256', $body), $sha);
	}

	/** @return iterable<string, array{string, string, int}> Scenario, expected refusal and bytes accepted into the sink. */
	public static function refusedResponses(): iterable {
		yield 'declared length stops before the body' => ['oversized-header', 'tooLarge', 0];
		yield 'chunked stream stops at the limit' => ['oversized-stream', 'tooLarge', AttachmentTlsOrigin::LIMIT];
		yield 'truncated body' => ['truncated', 'downloadFailed', strlen(AttachmentTlsOrigin::BYTES)];
		yield '302 redirect' => ['redirect', 'downloadFailed', 0];
		yield 'compressed response' => ['compressed', 'downloadFailed', 0];
		yield 'cURL timeout' => ['timeout', 'downloadTimedOut', 0];
	}

	#[DataProvider('refusedResponses')]
	public function testRefusedResponse(string $scenario, string $message, int $written): void {
		[$error, $actual] = $this->transfer($scenario);
		self::assertInstanceOf(ToolFailure::class, $error);
		$expected = $message === 'tooLarge' ? ImportMessages::tooLarge(AttachmentTlsOrigin::LIMIT) : ImportMessages::$message();
		self::assertSame($expected, $error->getMessage());
		self::assertSame($written, $actual);
		self::assertStringNotContainsString('synthetic-credential', $error->getMessage());
	}

	/** @return array{?Throwable, int, ?string, ?int, ?string} Error, bytes written to sink, body, size and SHA-256. */
	private function transfer(string $scenario): array {
		$origin = new AttachmentTlsOrigin($scenario);
		$sink = null;
		$pin = null;
		$requests = 0;
		try {
			$client = $this->createMock(IClient::class);
			$client->method('get')->willReturnCallback(function (string $url, array $options) use ($origin, $scenario, &$sink, &$pin, &$requests): IResponse {
				$requests++;
				$sink = $options['sink'];
				$pin = $options['curl'][\CURLOPT_RESOLVE] ?? null;
				// The fixture re-homes the production pin to an ephemeral loopback port. A missing or different pin
				// still fails because the reserved .invalid name has no DNS record.
				$host = AttachmentTlsOrigin::HOST;
				$options['curl'][\CURLOPT_RESOLVE] = $pin === ["$host:443:" . self::PIN] ? ["$host:$origin->port:127.0.0.1"] : [];
				$options['verify'] = $origin->certificate;
				if ($scenario === 'timeout') {
					$options['timeout'] = 0.5;
				}
				return $this->request(str_replace("$host/", "$host:$origin->port/", $url), $options);
			});
			$clients = $this->createMock(IClientService::class);
			$clients->method('newClient')->willReturn($client);
			$transport = new ImportTransport($this->createMock(IConfig::class));
			$download = new AttachmentDownload($clients, new AttachmentAddresses(static fn (string $host): array => [self::PIN]), $transport, new NullLogger());
			$host = AttachmentTlsOrigin::HOST;
			$attachment = AttachmentReference::parse(['download_url' => "https://$host/file?sig=synthetic-credential", 'file_id' => 'test'], [$host], new \Psr\Log\NullLogger());
			try {
				$file = $download->fetch($attachment, AttachmentTlsOrigin::LIMIT);
				try {
					$result = [null, $sink?->written(), stream_get_contents($file->stream()), $file->size, $file->sha256];
				} finally {
					$file->close();
				}
			} catch (ToolFailure $e) {
				$result = [$e, $sink?->written(), null, null, null];
			}
			self::assertInstanceOf(BoundedSink::class, $sink);
			self::assertSame(1, $requests);
			self::assertSame(["$host:443:" . self::PIN], $pin);
			self::assertFalse($sink->isWritable());
			return $result;
		} finally {
			$origin->close();
		}
	}
}
