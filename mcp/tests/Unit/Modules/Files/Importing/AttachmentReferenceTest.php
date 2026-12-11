<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\AttachmentReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The attachment link is admitted only as an HTTPS link of an exact allowed host, on port 443, without user
 * information or fragment; the refusal and warning omit the link, and a dump of the admitted
 * reference never shows it. The declared name and type are cleaned before a plan shows them.
 */
final class AttachmentReferenceTest extends TestCase {
	/** Marker standing for the signature of a signed link; it must never appear outside the reference. */
	private const SECRET = 'sig=SECRET-MARKER-123';
	/** Hosts the tests allow. */
	private const HOSTS = ['files.oaiusercontent.com'];

	/** @return void a regular ChatGPT link is admitted with its host, and the cleaned name and type */
	public function testAllowedHttpsLinkIsAdmitted(): void {
		$reference = AttachmentReference::parse([
			'download_url' => 'https://files.oaiusercontent.com/file-abc?se=1&' . self::SECRET,
			'file_id' => 'file-abc', 'mime_type' => 'Application/PDF; charset=binary', 'file_name' => "../../Re\u{202E}port\n.pdf",
		], self::HOSTS, new NullLogger());
		self::assertSame('files.oaiusercontent.com', $reference->host());
		self::assertSame('application/pdf', $reference->mimeType());
		self::assertSame('Report.pdf', $reference->fileName());
		self::assertStringContainsString(self::SECRET, $reference->url());
		self::assertStringNotContainsString(self::SECRET, print_r($reference, true));
		self::assertStringNotContainsString(self::SECRET, var_export($reference->__debugInfo(), true));
		ob_start();
		var_dump($reference);
		self::assertStringNotContainsString(self::SECRET, (string)ob_get_clean());
	}

	/** @return void the explicit port 443 is the same origin; absent name and type stay null */
	public function testExplicitPort443AndMissingMetadata(): void {
		$reference = AttachmentReference::parse(['download_url' => 'https://files.oaiusercontent.com:443/f?' . self::SECRET, 'file_id' => 'x', 'mime_type' => 'not a type'], self::HOSTS, new NullLogger());
		self::assertNull($reference->mimeType());
		self::assertNull($reference->fileName());
	}

	/** @return iterable<string, array{string,string,?string}> URL, reason, and expected safe host. */
	public static function refused(): iterable {
		$host = self::HOSTS[0];
		yield 'http' => ['http://' . $host . '/f?' . self::SECRET, 'invalid_link', $host];
		yield 'other host' => ['https://example.com/f?' . self::SECRET, 'host_refused', 'example.com'];
		yield 'suffix host' => ['https://' . $host . '.example.com/f?' . self::SECRET, 'host_refused', $host . '.example.com'];
		yield 'subdomain' => ['https://x.' . $host . '/f?' . self::SECRET, 'host_refused', 'x.' . $host];
		yield 'user info' => ['https://user:pass@' . $host . '/f?' . self::SECRET, 'invalid_link', $host];
		yield 'at trick' => ['https://' . $host . '@example.com/f?' . self::SECRET, 'invalid_link', 'example.com'];
		yield 'other port' => ['https://' . $host . ':8443/f?' . self::SECRET, 'invalid_link', $host];
		yield 'port out of range' => ['https://' . $host . ':99999/f?' . self::SECRET, 'invalid_link', null];
		yield 'non-numeric port' => ['https://' . $host . ':abc/f?' . self::SECRET, 'invalid_link', null];
		yield 'HTTPS without authority' => ['https:///f?' . self::SECRET, 'invalid_link', null];
		yield 'fragment' => ['https://' . $host . '/f?' . self::SECRET . '#x', 'invalid_link', $host];
		yield 'space' => ['https://' . $host . '/f ?' . self::SECRET, 'invalid_link', $host];
		yield 'control' => ['https://' . $host . "/f\r\n?" . self::SECRET, 'invalid_link', $host];
		yield 'IP literal' => ['https://93.184.216.34/f?' . self::SECRET, 'invalid_link', '93.184.216.34'];
		yield 'no path' => ['https://' . $host . '?' . self::SECRET, 'invalid_link', $host];
		yield 'backslash host' => ['https://' . $host . '\\@example.com/f?' . self::SECRET, 'invalid_link', 'example.com'];
		yield 'invalid host syntax' => ['https://bad%20host.example/f?' . self::SECRET, 'invalid_link', null];
		yield 'over 8 KiB' => ['https://' . $host . '/f?' . str_repeat('a', 8192) . self::SECRET, 'invalid_link', $host];
		yield 'empty' => ['', 'missing_link', null];
		yield 'hyphenated file ID' => ['file-abc123', 'missing_link', null];
		yield 'underscored file ID' => ['file_00000000abc', 'missing_link', null];
		yield 'internal file reference' => ['sediment://file_00000000abc', 'missing_link', null];
		yield 'missing scheme' => ['//' . $host . '/f', 'missing_link', null];
		yield 'missing host' => ['https:/f', 'missing_link', null];
	}

	/**
	 * @param string $url a link to refuse
	 * @param string $reason expected refusal reason
	 * @param string|null $host expected safe host in the log
	 * @return void one warning and a reason-specific refusal without the link
	 */
	#[DataProvider('refused')]
	public function testRefusalAndWarningNeverEchoTheLink(string $url, string $reason, ?string $host): void {
		$logger = $this->createMock(LoggerInterface::class);
		$context = ['app' => 'mcp', 'reason' => $reason];
		$warning = 'MCP chat attachment refused: {reason}';
		if ($host !== null) {
			$context['host'] = $host;
			$warning .= ' ({host})';
		}
		$logger->expects(self::once())->method('warning')->with($warning, $context);
		try {
			AttachmentReference::parse(['download_url' => $url, 'file_id' => 'x'], self::HOSTS, $logger);
			self::fail('Admitted ' . strlen($url) . ' bytes');
		} catch (ToolFailure $e) {
			$prefix = match ($reason) {
				'missing_link' => 'ChatGPT did not provide the attachment download link.',
				'invalid_link' => 'The attachment link is malformed or does not use HTTPS.',
				'host_refused' => 'The attachment host ' . $host . ' is not allowed.',
			};
			self::assertStringStartsWith($prefix, $e->getMessage());
			self::assertStringNotContainsString(self::SECRET, $e->getMessage());
			self::assertStringNotContainsString(self::SECRET, $e->getTraceAsString());
		}
	}

	/** @return void an empty host list refuses every link */
	public function testNoAllowedHostRefusesEverything(): void {
		$this->expectException(ToolFailure::class);
		AttachmentReference::parse(['download_url' => 'https://files.oaiusercontent.com/f', 'file_id' => 'x'], [], new NullLogger());
	}
}
