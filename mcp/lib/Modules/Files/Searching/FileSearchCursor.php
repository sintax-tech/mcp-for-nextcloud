<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCP\Security\ICrypto;
use Throwable;

/**
 * The page cursor of files_search: which search answered, by name or by content, and where it goes on.
 *
 * A position by name counts native rows, refused ones included, so its numbers have a fixed width, which keeps the length
 * of a cursor from telling them. A position by content is the IDs the caller already received, in ascending order and each
 * one as its distance from the one before, which keeps it short. Both are sealed with the instance's native authenticated
 * encryption, as in {@see TagSearchCursor}: a client can neither read it nor change it. The actor, the query, the folder
 * and the match are sealed as one digest, so a cursor only continues its own search. Every page of a search comes from
 * the same backend, even if the full-text search is turned on or off between two calls.
 */
final class FileSearchCursor {
	/** The search by file name. */
	public const NAME = 'name';
	/** The full-text search, over contents only. */
	public const CONTENT = 'content';
	/** The full-text search the way the automatic mode always asked for it, over contents and titles. */
	public const CONTENT_AND_TITLE = 'content_and_title';
	/** Most listed file IDs a content position carries; a search by content ends there. */
	public const LISTED = 500;
	/** Longest cursor accepted, in characters. A page of 25 files adds a few hundred; only 500 IDs as far apart as they can be come near it. */
	public const MAX_LENGTH = 20480;
	/** Version of the sealed content. */
	private const VERSION = 1;
	/** @var array<string, array{int, int}> fewest and most numbers the position of each backend has */
	private const POSITIONS = [self::NAME => [2, 2], self::CONTENT => [1, self::LISTED], self::CONTENT_AND_TITLE => [1, self::LISTED]];

	/** @param ICrypto $crypto the instance's native authenticated encryption */
	public function __construct(private ICrypto $crypto) {
	}

	/**
	 * @param FileSearch $search the search
	 * @param string $backend one of the three backends above
	 * @param list<int>|null $position where it goes on, null at the end
	 * @return string|null the sealed cursor, null at the end
	 */
	public function issue(FileSearch $search, string $backend, ?array $position): ?string {
		return $position === null ? null : $this->crypto->encrypt(json_encode(['v' => self::VERSION, 's' => self::digest($search), 'b' => $backend, 'p' => $backend === self::NAME ? base64_encode(pack('J*', ...$position)) : self::distances($position)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
	}

	/**
	 * @param string $cursor the cursor the caller sent back
	 * @param FileSearch $search the search of this call
	 * @return array{string, list<int>} the backend and the position
	 * @throws ToolFailure one generic refusal when it does not open or belongs to another search
	 */
	public function read(string $cursor, FileSearch $search): array {
		try {
			$data = strlen($cursor) <= self::MAX_LENGTH ? json_decode($this->crypto->decrypt($cursor), true) : null;
		} catch (Throwable) {
			$data = null;
		}
		$position = is_array($data) ? (($data['b'] ?? null) === self::NAME ? self::unpack($data['p'] ?? null) : self::ids($data['p'] ?? null)) : [];
		[$fewest, $most] = self::POSITIONS[is_array($data) && is_string($data['b'] ?? null) ? $data['b'] : ''] ?? [1, 0];
		if (count($position) < $fewest || count($position) > $most || ($data['v'] ?? null) !== self::VERSION || !is_string($data['s'] ?? null) || !hash_equals(self::digest($search), $data['s'])
			|| min($position) < 0) {
			throw new ToolFailure(SearchMessages::invalidCursor());
		}
		return [$data['b'], $position];
	}

	/** @param mixed $packed sealed position by name @return list<int> its numbers, none when malformed */
	private static function unpack(mixed $packed): array {
		$packed = is_string($packed) ? (string)base64_decode($packed, true) : '';
		return $packed !== '' && strlen($packed) % 8 === 0 ? array_values((array)unpack('J*', $packed)) : [];
	}

	/** @param list<int> $ids listed file IDs @return list<int> the lowest one, then the distance of each one from the one before */
	private static function distances(array $ids): array {
		sort($ids);
		return array_map(static fn (int $id, int $before): int => $id - $before, $ids, [0, ...array_slice($ids, 0, -1)]);
	}

	/** @param mixed $distances sealed position by content @return list<int> the file IDs in ascending order, none when malformed */
	private static function ids(mixed $distances): array {
		$ids = [];
		$id = 0;
		foreach (is_array($distances) && array_is_list($distances) ? $distances : [] as $distance) {
			if (!is_int($distance) || $distance < 1 || $distance > PHP_INT_MAX - $id) {
				return [];
			}
			$ids[] = $id += $distance;
		}
		return $ids;
	}

	/** @param FileSearch $search the search @return string the fixed-size digest that binds a cursor to it */
	private static function digest(FileSearch $search): string {
		return hash('sha256', 'mcp.files_search.cursor.v' . self::VERSION . "\0" . json_encode([$search->userId, $search->query, $search->path, $search->match], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
