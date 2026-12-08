<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use XMLReader;

/** Bounds the native libxml tree as well as PHP allocations before any editable part becomes a DOM. */
final class PptxEditLimits {
	/** Inflated bytes per editable or navigation XML part. */
	public const MAX_BYTES = 6291456;
	/** Streaming events plus attributes, bounding dense XML independently of bytes. */
	public const MAX_NODES = 393216;
	/** Maximum nesting, also bounding scanner stacks. */
	public const MAX_DEPTH = 64;
	/** Additional PHP segment-array bound, including empty inline breaks. */
	public const MAX_SEGMENTS = 55000;
	/** Paragraphs examined per presentation. */
	public const MAX_PARAGRAPHS = 100000;

	/** Static limits only. */
	private function __construct() {}

	/** @param string $xml bounded part @return void @throws ToolFailure for excessive native tree cost */
	public static function check(string $xml): void {
		if (strlen($xml) > self::MAX_BYTES) { throw new ToolFailure(OfficePptxMessages::editTooLarge()); }
		OfficeXml::stream($xml, static function (XMLReader $r) use ($xml): void {
			$nodes = 0;
			while ($r->read()) {
				$nodes += 1 + $r->attributeCount;
				if (strlen($xml) + 16 * $nodes > self::MAX_BYTES || $nodes > self::MAX_NODES || $r->depth > self::MAX_DEPTH) {
					throw new ToolFailure(OfficePptxMessages::editTooLarge());
				}
			}
		});
	}
}
