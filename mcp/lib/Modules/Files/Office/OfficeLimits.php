<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;

/** Ceilings of one OOXML package (DOCX, XLSX, PPTX), checked from the zip directory before any part is inflated. */
final class OfficeLimits {
	/** Most entries a package may hold. */
	public const MAX_ENTRIES = 2000;
	/** Largest single part once inflated: the zip-entry ceiling of every document read. */
	public const MAX_PART_BYTES = FileReadLimit::ZIP_ENTRY_MAX_BYTES;
	/** Largest sum of every part once inflated. */
	public const MAX_TOTAL_BYTES = 100 * 1024 * 1024;
	/** Highest inflated/compressed ratio of a part larger than {@see self::RATIO_FROM_BYTES}. */
	public const MAX_RATIO = 200;
	/** Parts smaller than this are never judged by their ratio: small XML compresses very well. */
	public const RATIO_FROM_BYTES = 1024 * 1024;
	/**
	 * Most processing instructions, comments and CDATA sections (`<?`, `<!`) one part may hold, counted on its bytes
	 * before any parser sees it: libxml keeps these nodes in memory until their parent closes, outside PHP's memory
	 * limit, even in a streaming reader. Office writes only the XML declaration.
	 */
	public const MAX_MARKUP = 1000;
	/** Most relationships one part may declare: links and media included, far above any real document. */
	public const MAX_RELATIONSHIPS = 10000;
	/** Most cells one spreadsheet row may hold: Excel's last column is XFD, the 16,384th. */
	public const MAX_COLUMNS = 16384;
	/**
	 * Longest start or end tag, in bytes, counted before any parser: libxml holds every attribute of the tag it is on, so
	 * this bounds the attributes of one element. Office's longest tags, the roots with their namespaces, take a few KiB.
	 */
	public const MAX_TAG_BYTES = 65536;

	/** Constants only. */
	private function __construct() {
	}
}
