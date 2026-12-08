<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Bounded native personal selection request; not an MCP-filtered query or a client-side result slice. */
final readonly class PersonalEventQuery {
	/**
	 * Native adapters must push pageSize/offset and the bounded window into their official query, not read all first.
	 * @param DateTimeImmutable $from Inclusive range start.
	 * @param DateTimeImmutable $to Exclusive range end, at most 90 elapsed days after from.
	 * @param int $page One-based native page, at most 10000.
	 * @param int $pageSize Native limit, from 1 to 50.
	 * @param string $search At most 100 UTF-8 characters; preserved exactly for the native search.
	 * @throws InvalidArgumentException For any invalid range, page or search; input is not clipped or echoed.
	 */
	public function __construct(public DateTimeImmutable $from, public DateTimeImmutable $to,
		public int $page = 1, public int $pageSize = 50, public string $search = '') {
		$last = $from->setTimezone(new DateTimeZone('UTC'))->modify('+90 days');
		if ($page < 1 || $page > 10000 || $pageSize < 1 || $pageSize > 50
			|| !mb_check_encoding($search, 'UTF-8') || str_contains($search, "\0") || mb_strlen($search, 'UTF-8') > 100
			|| $to <= $from || $to > $last) {
			throw new InvalidArgumentException('Invalid personal event query');
		}
	}

	/** @return int Native offset; no automatic follow-up page or post-read slicing is implied. */
	public function offset(): int {
		return ($this->page - 1) * $this->pageSize;
	}
}
