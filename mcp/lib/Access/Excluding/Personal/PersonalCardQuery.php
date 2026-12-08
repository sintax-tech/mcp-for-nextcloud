<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;

/**
 * One page of the owner's card picker (UI-SC, N5): one board, at most 50 cards, a search text of at most 100 UTF-8
 * characters kept exactly as typed, and the opaque cursor Deck's adapter returned for the previous page. The bounds are
 * checked here, before Deck is asked, so the limit always applies at the source.
 */
final readonly class PersonalCardQuery {
	/** Most cards one page asks Deck for. */
	public const MAX_PAGE_SIZE = 50;
	/** Longest search text, in UTF-8 characters. */
	public const MAX_SEARCH = 100;
	/** Longest opaque cursor, in bytes. */
	public const MAX_CURSOR = 256;

	/**
	 * @param string $boardId canonical positive decimal board id
	 * @param string $search search text, '' for none; preserved exactly
	 * @param string|null $cursor opaque cursor of the previous page, null for the first page
	 * @param int $pageSize cards per page, 1 to 50
	 * @throws InvalidArgumentException for any value outside these bounds
	 */
	public function __construct(public string $boardId, public string $search = '', public ?string $cursor = null, public int $pageSize = self::MAX_PAGE_SIZE) {
		if (!(new DecimalIdentity())->accepts($boardId)
			|| !mb_check_encoding($search, 'UTF-8') || str_contains($search, "\0") || mb_strlen($search) > self::MAX_SEARCH
			|| ($cursor !== null && ($cursor === '' || strlen($cursor) > self::MAX_CURSOR))
			|| $pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE) {
			throw new InvalidArgumentException('Invalid request');
		}
	}
}
