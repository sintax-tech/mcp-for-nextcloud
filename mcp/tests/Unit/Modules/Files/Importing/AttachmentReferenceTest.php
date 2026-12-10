<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\AttachmentReference;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The attachment link is admitted only as an HTTPS link of an exact allowed host, on port 443, without user
 * information or fragment; every refusal is the same fixed message without the link, and a dump of the admitted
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
		], self::HOSTS);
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
		$reference = AttachmentReference::parse(['download_url' => 'https://files.oaiusercontent.com:443/f?' . self::SECRET, 'file_id' => 'x', 'mime_type' => 'not a type'], self::HOSTS);
		self::assertNull($reference->mimeType());
		self::assertNull($reference->fileName());
	}

	/** @return iterable<string, array{string}> links that must be refused */
	public static function refused(): iterable {
		yield 'http' => ['http://files.oaiusercontent.com/f?' . self::SECRET];
		yield 'other host' => ['https://example.com/f?' . self::SECRET];
		yield 'suffix host' => ['https://files.oaiusercontent.com.example.com/f?' . self::SECRET];
		yield 'subdomain' => ['https://x.files.oaiusercontent.com/f?' . self::SECRET];
		yield 'user info' => ['https://user:pass@files.oaiusercontent.com/f?' . self::SECRET];
		yield 'at trick' => ['https://files.oaiusercontent.com@example.com/f?' . self::SECRET];
		yield 'other port' => ['https://files.oaiusercontent.com:8443/f?' . self::SECRET];
		yield 'fragment' => ['https://files.oaiusercontent.com/f?' . self::SECRET . '#x'];
		yield 'space' => ['https://files.oaiusercontent.com/f ?' . self::SECRET];
		yield 'control' => ["https://files.oaiusercontent.com/f\r\n?" . self::SECRET];
		yield 'ip literal' => ['https://93.184.216.34/f?' . self::SECRET];
		yield 'no path' => ['https://files.oaiusercontent.com?' . self::SECRET];
		yield 'backslash host' => ['https://files.oaiusercontent.com\\@example.com/f?' . self::SECRET];
		yield 'empty' => [''];
	}

	/**
	 * @param string $url a link to refuse
	 * @return void one fixed refusal that never contains the link
	 */
	#[DataProvider('refused')]
	public function testRefusalsAreFixedAndNeverEchoTheLink(string $url): void {
		try {
			AttachmentReference::parse(['download_url' => $url, 'file_id' => 'x'], self::HOSTS);
			self::fail('Admitted ' . strlen($url) . ' bytes');
		} catch (ToolFailure $e) {
			self::assertSame(ImportMessages::originRefused(), $e->getMessage());
			self::assertStringNotContainsString(self::SECRET, $e->getMessage());
			self::assertStringNotContainsString(self::SECRET, $e->getTraceAsString());
		}
	}

	/** @return void an empty host list refuses every link */
	public function testNoAllowedHostRefusesEverything(): void {
		$this->expectException(ToolFailure::class);
		AttachmentReference::parse(['download_url' => 'https://files.oaiusercontent.com/f', 'file_id' => 'x'], []);
	}
}
