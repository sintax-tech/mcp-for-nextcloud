<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;

/** FR-55: real Markdown reads and confirmed edits retain bytes over the MCP HTTP boundary. */
final class FileReadContentTest extends ExclusionTestCase {
	/** Valid UTF-8 Markdown, with BOM/CRLF and truncation, never absorbs result metadata or notices. */
	public function testMarkdownReadEditRoundTrip(): void {
		$client = $this->mcp();
		foreach ([false, true] as $truncated) {
			$prefix = $truncated ? "\u{FEFF}" . str_repeat('a', TextExtractor::MAX_CHARS - 2) . '😀' : "\u{FEFF}# Ata\r\nOlá 😀\r\n";
			$tail = $truncated ? "ç\r\nEND" : '';
			$original = $prefix . $tail;
			$name = $truncated ? 'large.md' : 'small.md';
			$file = $this->makeFile('home', $name, $original);
			$path = $this->path('home', $name);
			for ($cycle = 0; $cycle < 2; $cycle++) {
				$read = $client->tool('files_read', ['path' => $path]);
				self::assertTrue($read->ok(), $read->describe());
				self::assertSame([['type' => 'text', 'text' => $prefix]], $read->result()['content']);
				self::assertSame($prefix, $read->structured()['text']);
				self::assertSame($truncated, $read->structured()['truncated']);
				self::assertTrue($read->structured()['lossless']);
				self::assertSame(strlen($original), $read->structured()['size']);
				// A truncated prefix is not a replacement; only this fixture knows the original tail.
				$args = ['path' => $path, 'content' => $read->text() . $tail, 'etag' => $read->structured()['etag']];
				$plan = $client->tool('files_edit', $args);
				self::assertTrue($plan->ok(), $plan->describe());
				self::assertTrue($plan->structured()['requiresConfirmation']);
				self::assertSame('', $plan->structured()['diff']);
				self::assertSame($original, $file->getContent());
				$write = $client->write('files_edit', $args);
				self::assertTrue($write->ok(), $write->describe());
				self::assertSame('', $write->json()['diff']);
				self::assertSame($original, $file->getContent());
			}
		}
	}
}
