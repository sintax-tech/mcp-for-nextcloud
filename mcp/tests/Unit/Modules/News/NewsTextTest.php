<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\News;

use OCA\Mcp\Modules\News\Presentation\NewsText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exercises News HTML-to-plain-text conversion, bidi/control neutralization, and URL validation. */
final class NewsTextTest extends TestCase {
	/** @return void Clean scrubs invalid UTF-8, normalizes newlines, and strips bidi and control chars. */
	public function testCleanNeutralizesBidiControlsAndInvalidUtf8(): void {
		$raw = "Hello\u{202E} \u{202A}world\u{2066}\u{2069}\u{200E}\u{200F}\u{061C}\x00\x07\x0B\x1F\x7F\xC2\x85\r\n\tline\fend\xFF!";
		self::assertSame("Hello world\n\tline\nend?!", NewsText::clean($raw));
	}

	/** @return void Labels mark controls, preserve null, and bound length. */
	public function testLabelHandlesNullControlCharsAndMaxLength(): void {
		self::assertNull(NewsText::label(null));
		self::assertSame('Feed�Title�Next', NewsText::label("  Feed\u{202E}\n\tTitle\r\nNext  "));
		$long = str_repeat('a', NewsText::MAX_LABEL_CHARS + 50);
		self::assertSame(NewsText::MAX_LABEL_CHARS, mb_strlen((string)NewsText::label($long), 'UTF-8'));
	}

	/** @return void HTML bodies strip dangerous blocks, decode entities safely, and track truncation. */
	public function testBodyStripsHtmlDecodesEntitiesNeutralizesAfterDecodeAndTruncates(): void {
		$html = '<head><title>Secret</title></head><!-- comment --><style>body{color:red}</style>'
			. '<script>alert(1)</script><h1>Headline&#x202E;</h1><p>Alpha &amp; Beta<br>Gamma &#60;tag&#62;</p>'
			. '<ul><li>First</li><li>Second</li></ul>';
		$full = NewsText::body($html);
		self::assertFalse($full['truncated']);
		self::assertSame("Headline�\n\nAlpha & Beta\nGamma <tag>\n\nFirst\n\nSecond", $full['text']);
		self::assertSame(mb_strlen($full['text'], 'UTF-8'), $full['totalChars']);

		$clipped = NewsText::body($html, 8);
		self::assertTrue($clipped['truncated']);
		self::assertSame('Headline', $clipped['text']);
		self::assertSame($full['totalChars'], $clipped['totalChars']);

		self::assertSame(['text' => '', 'truncated' => false, 'totalChars' => 0], NewsText::body(null));
		self::assertSame(['text' => '', 'truncated' => false, 'totalChars' => 0], NewsText::body("  \n "));
		self::assertSame('H', NewsText::body('<p>Hello</p>', 0)['text']);
	}

	public function testEncodedHiddenCharactersAreMarkedAsOneRun(): void {
		$html = '<p>Visible&#x200B;&#xE0041;&#x202E;&#x2028;</p><p>می&#x200C;روم 👩&#x200D;💻 soft&shy;hyphen</p>';
		self::assertSame("Visible�\n\nمی\u{200C}روم 👩\u{200D}💻 soft\u{00AD}hyphen", NewsText::body($html)['text']);
	}

	/** @return iterable<string, array{string,string}> Malformed HTML and non-textual nodes. */
	public static function htmlFragments(): iterable {
		yield 'unterminated script' => ['<p>Visible</p><script src="example">hide > everything', 'Visible'];
		yield 'unterminated style' => ['Visible<style>hide > everything', 'Visible'];
		yield 'CDATA with a greater-than sign' => ['Before<![CDATA[hide> more hidden]]>After', 'BeforeAfter'];
		yield 'unterminated CDATA' => ['Before<![CDATA[hide> more hidden', 'Before'];
		yield 'style-like quoted attribute' => ['<a title="<style>">Keep</a> <b title="</style>">visible</b>', 'Keep visible'];
		yield 'nested non-textual subtree' => ['Before<template><div>hide</div></template>After', 'BeforeAfter'];
		yield 'fake head end inside script' => ['<head><script>"</head>";</script>secret</head>Visible', 'Visible'];
		yield 'malformed self-closing script' => ['Before<script src=x/>hidden</script>After', 'BeforeAfter'];
		yield 'comments' => ['Before<!--hide > everything--!>After', 'BeforeAfter'];
	}

	/** @return void Only visible text survives malformed HTML. */
	#[DataProvider('htmlFragments')]
	public function testBodyExtractsOnlyVisibleText(string $html, string $expected): void {
		self::assertSame($expected, NewsText::body($html)['text']);
	}

	/** @return void A 45 MiB body under a 128 MiB process limit is clipped before conversion. */
	#[RunInSeparateProcess]
	public function testPreviewBoundsConversionMemoryBeforeParsing(): void {
		ini_set('memory_limit', '128M');
		$html = str_pad('<p>0123456789</p><!--', 45 * 1024 * 1024, 'a');
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$body = NewsText::body($html, 10);
		$peak = memory_get_peak_usage() - $before;
		self::assertLessThan(4 * 1024 * 1024, $peak);
		self::assertSame(['text' => '0123456789', 'truncated' => true, 'totalChars' => null], $body);
	}

	/** @return void Only http and https URLs with a host pass; dangerous schemes and whitespace fail closed. */
	public function testSafeUrlRejectsUnsafeSchemesAndWhitespace(): void {
		self::assertSame('https://example.com/post?a=1#top', NewsText::safeUrl(" https://example.com/post?a=1#top\u{202E} "));
		self::assertSame('http://news.local/rss.xml', NewsText::safeUrl('http://news.local/rss.xml'));
		self::assertNull(NewsText::safeUrl(null));
		self::assertNull(NewsText::safeUrl(''));
		self::assertNull(NewsText::safeUrl('javascript:alert(1)'));
		self::assertNull(NewsText::safeUrl('data:text/html,<script>alert(1)</script>'));
		self::assertNull(NewsText::safeUrl('file:///etc/passwd'));
		self::assertNull(NewsText::safeUrl('ftp://example.com/feed.xml'));
		self::assertNull(NewsText::safeUrl('/relative/path'));
		self::assertNull(NewsText::safeUrl('https://'));
		self::assertNull(NewsText::safeUrl('https://example.com/has space'));
	}

	/** @return void Publication dates format positive Unix timestamps in UTC ISO-8601 and map zero/null to null. */
	public function testIsoDateFormatsUtcTimestamps(): void {
		self::assertNull(NewsText::isoDate(null));
		self::assertNull(NewsText::isoDate(0));
		self::assertNull(NewsText::isoDate(-5));
		self::assertSame('2026-01-02T03:04:05Z', NewsText::isoDate(1767323045));
	}
}
