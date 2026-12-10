<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Reading;

use OCA\Mcp\Modules\News\NewsRefusal;

/** An exclusive publication-date/ID boundary and the first page's maximum native item ID. */
final readonly class NewsCursor {
	public const MAX_LENGTH = 192;

	/**
	 * @param int $anchor Highest native item ID at the start of the first page.
	 * @param array{int,int} $before Publication date (zero when missing) and ID of the last returned item.
	 */
	public function __construct(public int $anchor, public array $before) {
	}

	/** @param string $query Fingerprint of the owner and filters. @return string Opaque continuation cursor. */
	public function encode(string $query): string {
		$data = json_encode([1, $query, $this->anchor, ...$this->before], JSON_THROW_ON_ERROR);
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	/**
	 * @param string $cursor Opaque continuation cursor from the tool response.
	 * @param string $query Fingerprint of the owner and filters.
	 * @return self Validated pagination boundary.
	 * @throws NewsRefusal When the cursor is malformed or is for a different query.
	 */
	public static function decode(string $cursor, string $query): self {
		$raw = strlen($cursor) <= self::MAX_LENGTH ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
		$data = $raw === false ? null : json_decode($raw, true, 4);
		if (!is_array($data) || !array_is_list($data) || count($data) !== 5) {
			throw NewsRefusal::invalidCursor();
		}
		[$version, $fingerprint, $anchor, $date, $id] = $data;
		if ($version !== 1 || !is_string($fingerprint) || !hash_equals($query, $fingerprint)
			|| !is_int($anchor) || !is_int($date) || !is_int($id) || $id < 1 || $anchor < $id) {
			throw NewsRefusal::invalidCursor();
		}
		return new self($anchor, [$date, $id]);
	}
}
