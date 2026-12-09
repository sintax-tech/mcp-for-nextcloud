<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use XMLReader;

/** Bounds the native libxml tree as well as PHP allocations before any editable part becomes a DOM. */
final class PptxEditLimits {
	/** Maximum stored archive size, independent of the configured Files read limit. */
	public const MAX_ARCHIVE_BYTES = FileReadLimit::DEFAULT_MAX_BYTES;
	/** Archive bytes already covered by the measured full XML allowance. */
	private const ARCHIVE_BASE_BYTES = 7 * 1024 * 1024;
	/** Maximum weighted bytes for each XML part. */
	public const MAX_BYTES = 6 * 1024 * 1024;
	/** Total inflated navigation, slide and notes XML admitted to one search. */
	public const MAX_SCAN_BYTES = 12 * 1024 * 1024;
	/** Combined weighted XML cost, also bounding work on many small but dense parts. */
	public const MAX_SCAN_COST = 48 * 1024 * 1024;
	/** Maximum nesting, also bounding scanner stacks. */
	public const MAX_DEPTH = 64;
	/** Additional PHP segment-array bound, including empty inline breaks. */
	public const MAX_SEGMENTS = 55000;
	/** Paragraphs examined per presentation. */
	public const MAX_PARAGRAPHS = 100000;

	/** Static limits only. */
	private function __construct() {}

	/** @param int $bytes stored archive size @return int safe limit for the editable XML part */
	public static function partBudget(int $bytes): int {
		// The editor keeps the input/output or output/read-back pair live. Each extra four archive
		// bytes replace one weighted XML byte in the RSS envelope. Unchanged media stays compressed.
		return self::MAX_BYTES - intdiv(max(0, $bytes - self::ARCHIVE_BASE_BYTES), 4);
	}

	/** @param int $cost inflated or weighted XML size @param int $budget allowance for this archive @return void */
	public static function assertFitsArchive(int $cost, int $budget): void {
		if ($cost > $budget) {
			throw new ToolFailure(OfficePptxMessages::archiveXmlTooLarge());
		}
	}

	/**
	 * @param string $xml XML to preflight
	 * @param string|null $refusal translated message identifying a scanned slide or notes part
	 * @return int the weighted cost of the part
	 * @throws ToolFailure when the part exceeds the available budget or nesting limit
	 */
	public static function check(string $xml, ?string $refusal = null): int {
		$cost = strlen($xml);
		if ($cost > self::MAX_BYTES) {
			throw new ToolFailure($refusal ?? OfficePptxMessages::editTooLarge());
		}
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($cost, $refusal): int {
			while ($reader->read()) {
				$cost += 16 * (1 + $reader->attributeCount);
				// These nodes retain their own content in the native DOM, even when tiny.
				if ($reader->nodeType === XMLReader::PI || $reader->nodeType === XMLReader::COMMENT) {
					$cost += 32;
				}
				if ($cost > self::MAX_BYTES || $reader->depth > self::MAX_DEPTH) {
					throw new ToolFailure($refusal ?? OfficePptxMessages::editTooLarge());
				}
			}
			return $cost;
		});
	}
}
