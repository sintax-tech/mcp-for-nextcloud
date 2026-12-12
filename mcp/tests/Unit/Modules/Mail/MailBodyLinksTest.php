<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Mail\Presentation\MailBodyLinks;
use OCA\Mcp\Modules\Mail\Presentation\MailBodyText;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The opt-in body projection returns the sender's eligible destinations without loading them. */
final class MailBodyLinksTest extends TestCase {
	/** @return void Buttons and linked labels have numbers, repeated destinations reuse a number, and URLs shown as labels stay inline. */
	public function testButtonsAndLabelsAreNumberedByTheirDestination(): void {
		$html = '<p><a class="button" href="https://example.test/report?x=1&amp;y=2"><span>Open report</span></a> '
			. '<a href="https://example.test/report?x=1&amp;y=2">Click here</a> '
			. '<a href="http://example.test/help">&nbsp;http://example.test/help&#x202F;</a> '
			. '<a href="MAILTO:support@example.test">Email us</a>'
			. '<img src="https://example.test/pixel.gif"></p>';
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame("Open report [1] Click here [1] http://example.test/help\u{202F} Email us [2]", $body['text']);
		self::assertSame([
			['number' => 1, 'url' => 'https://example.test/report?x=1&y=2'],
			['number' => 2, 'url' => 'MAILTO:support@example.test'],
		], $body['links']);
		self::assertSame(0, $body['discardedLinkCount']);
		self::assertFalse($body['linksTruncated']);
		self::assertStringContainsString('Never open them automatically', $body['linkNotice']);
	}

	/** @return iterable<string, array{string, string, list<string>}> HTML, numbered body and the destinations in order */
	public static function referencesBeforeTrailingSpace(): iterable {
		$a = 'https://example.test/a';
		$b = 'https://example.test/b';
		yield 'trailing space' => ['<a href="' . $a . '">Click here </a>to view', 'Click here [1] to view', [$a]];
		yield 'whitespace after an inline element' => ['<a href="' . $a . '"><b>Pay</b> </a>today', 'Pay [1] today', [$a]];
		yield 'block inside the anchor' => ['<a href="' . $a . '"><div>Pay now</div></a>after', "Pay now [1]\n\nafter", [$a]];
		yield 'nested anchors' => ['<a href="' . $a . '">A <a href="' . $b . '">B</a></a>', 'A [1] B [2]', [$a, $b]];
	}

	/** @return void A reference follows its label before any trailing whitespace or block break. */
	#[DataProvider('referencesBeforeTrailingSpace')]
	public function testReferencesKeepTheSeparationAfterTheLabel(string $html, string $expected, array $urls): void {
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame($expected, $body['text']);
		self::assertSame($urls, array_column($body['links'], 'url'));
		self::assertSame(MailBodyText::from('', $html, 200)['text'], preg_replace('/ \[\d+\]/', '', $body['text']));
	}

	/** @return iterable<string, array{string, string}> HTML5 whitespace entity and its normalized text */
	public static function html5Whitespace(): iterable {
		yield 'tab' => ['&Tab;', ' c'];
		yield 'newline' => ['&NewLine;', "\n\nc"];
	}

	/** @return void Internal link validation markers must not interrupt normal whitespace folding. */
	#[DataProvider('html5Whitespace')]
	public function testHtml5WhitespaceUsesTheNormalBodySpacing(string $entity, string $suffix): void {
		$html = '<a href="https://example.test/">Read</a> ' . $entity . 'c';
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame('Read [1]' . $suffix, $body['text']);
		self::assertSame(MailBodyText::from('', $html, 200)['text'], str_replace(' [1]', '', $body['text']));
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
		yield 'literal newline' => ["https://example.test/a\nb"];
		yield 'literal tab' => ["https://example.test/a\tb"];
		yield 'literal NUL' => ["https://example.test/a\0b"];
		yield 'numeric control' => ['https://example.test/a&#1;b'];
		yield 'numeric newline' => ['https://example.test/a&#13;&#10;b'];
		yield 'numeric NUL' => ['https://example.test/a&#x0000;b'];
		yield 'named control' => ['https://example.test/a&NewLine;b'];
		yield 'named delimiter' => ['https:&sol;&sol;example.test/'];
		yield 'would decode again' => ['https://example.test/&amp;sol;'];
		yield 'bidi' => ["https://example.test/a\u{202E}b"];
		yield 'format control' => ['https://example.test/a&#x200b;b'];
		yield 'markup' => ['https://example.test/&lt;b&gt;'];
		yield 'too long' => ['https://example.test/' . str_repeat('a', MailBodyLinks::MAX_URL_BYTES)];
		yield 'mailto recipient control' => ['mailto:note%00@example.test'];
		yield 'mailto subject control' => ['mailto:note@example.test?subject=hello%0D%0Aworld'];
		yield 'mailto header name control' => ['mailto:note@example.test?sub%0Aject=hello'];
		yield 'mailto header format control' => ['mailto:note@example.test?cc=copy%EF%BB%BF@example.test'];
	}

	/** @return void Discard a bad destination without inventing a cleaned URL or losing its label. */
	#[DataProvider('rejectedUrls')]
	public function testASuspectDestinationIsCountedAndOmitted(string $url): void {
		$body = MailBodyLinks::fromHtml('<a href="' . $url . '">Open</a>', 200);
		self::assertSame('Open', $body['text']);
		self::assertSame([], $body['links']);
		self::assertSame(1, $body['discardedLinkCount']);
	}

	/** @return void A number written by the sender and a partially cut generated marker cannot expose a destination. */
	public function testLinksFollowOnlyCompleteReferencesWithinTheBodyLimit(): void {
		$html = '<p>[2] Café <a href="https://example.test/a">First</a> '
			. '<a href="https://example.test/b">Second</a></p>';
		$body = MailBodyLinks::fromHtml($html, mb_strlen('[2] Café First [1] Second ['));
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
		$body = MailBodyLinks::fromHtml($html, 4000);
		self::assertCount(MailBodyLinks::MAX_LINKS, $body['links']);
		self::assertStringEndsWith('Link 51' . "\n\n" . 'Again [1]', $body['text']);
		self::assertSame(0, $body['discardedLinkCount']);
		self::assertFalse($body['truncated']);
		self::assertTrue($body['linksTruncated']);
		self::assertStringContainsString('50-link limit', $body['linkNotice']);
	}

	/** @return void Only the body may carry percent-encoded line breaks; ordinary prefilled fields are reported as data. */
	public function testMailtoMayPrefillFieldsAndCarryALineBreakInTheBody(): void {
		$html = '<a href="mailto:note@example.test?bcc=copy@example.test&amp;subject=Hello&amp;BODY=One%0D%0ATwo">Compose</a>';
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame('Compose [1]', $body['text']);
		self::assertSame([['number' => 1, 'url' => 'mailto:note@example.test?bcc=copy@example.test&subject=Hello&BODY=One%0D%0ATwo']], $body['links']);
		self::assertStringContainsString('can prefill to, cc, bcc, subject and body', $body['linkNotice']);
	}

	/** @return iterable<string, array{string, string}> fallback image label by request language */
	public static function imageLabels(): iterable {
		yield 'English' => ['en', 'image'];
		yield 'Portuguese' => ['pt_BR', 'imagem'];
		yield 'Spanish' => ['es', 'imagen'];
		yield 'German' => ['de', 'Bild'];
	}

	/** @return void Image buttons use their alt text or the localized label, and never contribute their src as a destination. */
	#[DataProvider('imageLabels')]
	public function testImageButtonsHaveALabel(string $language, string $label): void {
		Translator::use(new JsonL10n($language));
		try {
			$html = '<a href="https://example.test/a"><img alt="&nbsp;Open &amp; view " src="https://example.test/pixel"></a> '
				. '<a href="https://example.test/b"><img alt="&nbsp;"></a>';
			$body = MailBodyLinks::fromHtml($html, 200);
			self::assertSame("Open & view [1] $label [2]", $body['text']);
			self::assertSame(['https://example.test/a', 'https://example.test/b'], array_column($body['links'], 'url'));
		} finally {
			Translator::reset();
		}
	}

	/** @return void Marking unsafe attributes leaves body neutralization to the normal Mail formatter. */
	public function testBodyKeepsItsFormattingAndDropsBidiControls(): void {
		$html = "<p>\u{FEFF}می\u{200C}خواهم 👨\u{200D}👩\u{200D}👧 soft\u{00AD}hyphen "
			. "a\u{200B}\u{E0041}\u{200C}\u{202E}b c\u{FEFF}d A\0B &#1; C \u{FFFD} "
			. '<a href="https://example.test/read">Read&#x2028;more</a></p>';
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame("\u{FEFF}می\u{200C}خواهم 👨\u{200D}👩\u{200D}👧 soft\u{00AD}hyphen "
			. "a�\u{200C}b c�d AB &#1; C \u{FFFD} Read�more [1]", $body['text']);
		self::assertSame(MailBodyText::from('', $html, 200)['text'], str_replace(' [1]', '', $body['text']));
	}

	public function testReferenceDoesNotSplitAHiddenRunAcrossTheAnchorBoundary(): void {
		$html = "<p><a href=\"https://example.test/read\">Read\u{200B}</a>\u{E0041}more</p>";
		$body = MailBodyLinks::fromHtml($html, 200);
		self::assertSame('Read [1]�more', $body['text']);
		self::assertSame(MailBodyText::from('', $html, 200)['text'], str_replace(' [1]', '', $body['text']));
	}

	/** @return void An invalid byte in text is repaired and only the destination containing an invalid byte is discarded. */
	public function testInvalidUtf8DoesNotDisableOtherLinks(): void {
		$previous = mb_substitute_character();
		mb_substitute_character('none');
		try {
			$html = "<p>Caf\xE9</p><p><a href=\"https://example.test/ab\xE9cd\">Invalid</a> "
				. '<a href="https://example.test/ok">Valid</a></p>';
			$body = MailBodyLinks::fromHtml($html, 200);
			self::assertSame("Caf\u{FFFD}\n\nInvalid Valid [1]", $body['text']);
			self::assertSame([['number' => 1, 'url' => 'https://example.test/ok']], $body['links']);
			self::assertSame(1, $body['discardedLinkCount']);
			self::assertSame('none', mb_substitute_character());
		} finally {
			mb_substitute_character($previous);
		}
	}
}
