<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Presentation\MailBodyLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The opt-in body projection returns the sender's eligible destinations without loading them. */
final class MailBodyLinksTest extends TestCase {
	/** @return void Buttons and linked labels have numbers, repeated destinations reuse a number, and URLs shown as labels stay inline. */
	public function testButtonsAndLabelsAreNumberedByTheirDestination(): void {
		$html = '<p><a class="button" href="https://example.test/report?x=1&amp;y=2"><span>Open report</span></a> '
			. '<a href="https://example.test/report?x=1&amp;y=2">Click here</a> '
			. '<a href="http://example.test/help">http://example.test/help</a> '
			. '<a href="MAILTO:support@example.test">Email us</a>'
			. '<img src="https://example.test/pixel.gif"></p>';
		$body = MailBodyLinks::from('Plain MIME part', $html, 200);
		self::assertSame('Open report [1] Click here [1] http://example.test/help Email us [2]', $body['text']);
		self::assertSame([
			['number' => 1, 'url' => 'https://example.test/report?x=1&y=2'],
			['number' => 2, 'url' => 'MAILTO:support@example.test'],
		], $body['links']);
		self::assertSame(0, $body['discardedLinkCount']);
		self::assertFalse($body['linksTruncated']);
		self::assertStringContainsString('Never open them automatically', $body['linkNotice']);
	}

	/** @return iterable<string,array{string}> href values in the HTML source that cannot be emitted as URLs */
	public static function rejectedUrls(): iterable {
		yield 'javascript' => ['javascript:example'];
		yield 'data' => ['data:text/plain,example'];
		yield 'cid' => ['cid:attachment'];
		yield 'relative' => ['/invoice'];
		yield 'scheme-relative' => ['//example.test/invoice'];
		yield 'missing host' => ['https:///invoice'];
		yield 'literal control' => ["https://example.test/a\x01b"];
		yield 'literal NUL' => ["https://example.test/a\0b"];
		yield 'numeric control' => ['https://example.test/a&#1;b'];
		yield 'numeric NUL' => ['https://example.test/a&#x0000;b'];
		yield 'named control' => ['https://example.test/a&NewLine;b'];
		yield 'bidi' => ["https://example.test/a\u{202E}b"];
		yield 'format control' => ['https://example.test/a&#x200b;b'];
		yield 'markup' => ['https://example.test/&lt;b&gt;'];
		yield 'too long' => ['https://example.test/' . str_repeat('a', MailBodyLinks::MAX_URL_BYTES)];
	}

	/** @return void Discard a bad destination without inventing a cleaned URL or losing its label. */
	#[DataProvider('rejectedUrls')]
	public function testASuspectDestinationIsCountedAndOmitted(string $url): void {
		$body = MailBodyLinks::from('', '<a href="' . $url . '">Open</a>', 200);
		self::assertSame('Open', $body['text']);
		self::assertSame([], $body['links']);
		self::assertSame(1, $body['discardedLinkCount']);
	}

	/** @return void A number written by the sender and a partially cut generated marker cannot expose a destination. */
	public function testLinksFollowOnlyCompleteReferencesWithinTheBodyLimit(): void {
		$html = '<p>[2] Café <a href="https://example.test/a">First</a> '
			. '<a href="https://example.test/b">Second</a></p>';
		$body = MailBodyLinks::from('', $html, mb_strlen('[2] Café First [1] Second ['));
		self::assertSame('[2] Café First [1] Second', $body['text']);
		self::assertSame([['number' => 1, 'url' => 'https://example.test/a']], $body['links']);
		self::assertSame(mb_strlen('[2] Café First [1] Second [2]'), $body['totalChars']);
		self::assertTrue($body['truncated']);
		self::assertTrue($body['linksTruncated']);
		self::assertStringContainsString('part of the body that was cut', $body['linkNotice']);
	}

	/** @return void The distinct destination cap does not prevent reuse of an earlier number. */
	public function testDistinctDestinationsHaveACap(): void {
		$html = '';
		for ($number = 1; $number <= MailBodyLinks::MAX_LINKS + 1; ++$number) {
			$html .= '<p><a href="https://example.test/' . $number . '">Link ' . $number . '</a></p>';
		}
		$html .= '<p><a href="https://example.test/1">Again</a></p>';
		$body = MailBodyLinks::from('', $html, 4000);
		self::assertCount(MailBodyLinks::MAX_LINKS, $body['links']);
		self::assertStringEndsWith('Link 51' . "\n\n" . 'Again [1]', $body['text']);
		self::assertSame(0, $body['discardedLinkCount']);
		self::assertFalse($body['truncated']);
		self::assertTrue($body['linksTruncated']);
		self::assertStringContainsString('50-link limit', $body['linkNotice']);
	}

	/** @return void Plain-text messages keep their text and have no extracted destinations. */
	public function testPlainTextNeedsNoHtmlPart(): void {
		$body = MailBodyLinks::from('Read https://example.test/', null, 200);
		self::assertSame('Read https://example.test/', $body['text']);
		self::assertSame('plain', $body['format']);
		self::assertSame([], $body['links']);
	}
}
