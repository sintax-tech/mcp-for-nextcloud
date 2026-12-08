<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;
use JsonException;

/** Bounded personal navigation state bound to actor and query; no content and no authority in the token. */
final class PersonalCardCursor {
	/** @param string|null $cursor Previous opaque navigation token. @param string $context Actor/mode/board/query/page-size binding.
	 * @return array{page:int,stack:int,offset:int,stamp:?int} Validated navigation state.
	 * @throws InvalidArgumentException On malformed, foreign or out-of-bounds state.
	 */
	public function open(?string $cursor, string $context): array {
		if ($cursor === null) { return ['page' => 1, 'stack' => 0, 'offset' => 0, 'stamp' => null]; }
		try {
			if (strlen($cursor) > 256 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) { throw new InvalidArgumentException(); }
			$raw = base64_decode(strtr($cursor, '-_', '+/'), true);
			if ($raw === false) { throw new InvalidArgumentException(); }
			$value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
			if (!is_array($value) || !array_is_list($value) || count($value) !== 5 || $value[0] !== hash('sha256', $context)
				|| !is_int($value[1]) || $value[1] < 1 || $value[1] > 10000
				|| !is_int($value[2]) || $value[2] < 0
				|| !is_int($value[3]) || $value[3] < 0 || $value[3] > 500000
				|| ($value[4] !== null && (!is_int($value[4]) || $value[4] < 0))) { throw new InvalidArgumentException(); }
			return ['page' => $value[1], 'stack' => $value[2], 'offset' => $value[3], 'stamp' => $value[4]];
		} catch (JsonException|InvalidArgumentException) { throw new InvalidArgumentException('Invalid personal card cursor'); }
	}

	/** @param string $context Same actor/query binding. @param array{page:int,stack:int,offset:int,stamp:?int} $state Current validated page.
	 * @param int $stack Last native stack ID (inclusive only while its card offset is positive). @param int $offset Next native row offset.
	 * @param int|null $stamp Native last_modified cursor; no synthetic ID tie breaker is added.
	 * @return string|null Next opaque token, or null at the page ceiling.
	 */
	public function next(string $context, array $state, int $stack, int $offset, ?int $stamp): ?string {
		if ($state['page'] >= 10000) { return null; }
		$raw = json_encode([hash('sha256', $context), $state['page'] + 1, $stack, $offset, $stamp], JSON_THROW_ON_ERROR);
		$token = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
		$this->open($token, $context);
		return $token;
	}
}
