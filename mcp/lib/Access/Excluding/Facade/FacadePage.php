<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** One global page of an already coherent and ordered snapshot, without provider pagination or policy I/O. */
final class FacadePage {
	/** Pure projection only. */
	private function __construct() {}

	/**
	 * @param int $page One-based global page, checked before calling the snapshot reader.
	 * @return void
	 * @throws InvalidArgumentException For an invalid page, without clipping it.
	 */
	public static function validate(int $page): void {
		if ($page < 1 || $page > 10000) {
			throw new InvalidArgumentException('Item protection unavailable');
		}
	}

	/**
	 * @param array $snapshot Complete common reader result, ordered before pagination.
	 * @param string $field Exactly marks or entries.
	 * @param int $page One-based global page.
	 * @return array{revision:string,items:list<array>,page:int,pageSize:int,hasMore:bool} One global slice.
	 * @throws PolicyUnavailable For an incomplete snapshot; never substitutes an empty list.
	 */
	public static function project(array $snapshot, string $field, int $page): array {
		self::validate($page);
		if (!in_array($field, ['marks', 'entries'], true) || !is_string($snapshot['revision'] ?? null)
			|| !is_array($snapshot[$field] ?? null) || !array_is_list($snapshot[$field])) {
			throw new PolicyUnavailable('Item protection snapshot unavailable');
		}
		$offset = ($page - 1) * 50;
		return ['revision' => $snapshot['revision'], 'items' => array_slice($snapshot[$field], $offset, 50),
			'page' => $page, 'pageSize' => 50, 'hasMore' => count($snapshot[$field]) > $offset + 50];
	}
}
