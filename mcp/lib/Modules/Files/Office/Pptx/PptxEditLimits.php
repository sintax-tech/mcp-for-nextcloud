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
	/** Maximum weighted bytes for one navigation part or the combined slide/notes search. */
	public const MAX_BYTES = 6291456;
	/** Maximum nesting, also bounding scanner stacks. */
	public const MAX_DEPTH = 64;
	/** Additional PHP segment-array bound, including empty inline breaks. */
	public const MAX_SEGMENTS = 55000;
	/** Paragraphs examined per presentation. */
	public const MAX_PARAGRAPHS = 100000;

	/** Static limits only. */
	private function __construct() {}

	/**
	 * @param string $xml XML to preflight
	 * @param int $budget remaining weighted bytes for this operation
	 * @return int weighted bytes consumed
	 * @throws ToolFailure when the part exceeds the available budget or nesting limit
	 */
	public static function check(string $xml, int $budget = self::MAX_BYTES): int {
		$cost = strlen($xml);
		if ($cost > $budget) {
			throw new ToolFailure(OfficePptxMessages::editTooLarge());
		}
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($cost, $budget): int {
			while ($reader->read()) {
				$cost += 16 * (1 + $reader->attributeCount);
				// These nodes retain their own content in the native DOM, even when tiny.
				if ($reader->nodeType === XMLReader::PI || $reader->nodeType === XMLReader::COMMENT) {
					$cost += 32;
				}
				if ($cost > $budget || $reader->depth > self::MAX_DEPTH) {
					throw new ToolFailure(OfficePptxMessages::editTooLarge());
				}
			}
			return $cost;
		});
	}
}
