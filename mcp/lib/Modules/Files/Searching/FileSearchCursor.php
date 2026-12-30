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
 * The position counts native rows, refused ones included, so it is sealed with the instance's native authenticated
 * encryption, as in {@see TagSearchCursor}: a client can neither read it nor change it. The actor, the query, the folder
 * and the match are sealed as one digest, so a cursor only continues its own search. Every page of a search comes from
 * the same backend, even if the full-text search is turned on or off between two calls.
 */
final class FileSearchCursor {
	/** The search by file name. */
	public const NAME = 'name';
	/** The full-text search. */
	public const CONTENT = 'content';
	/** Longest cursor accepted, in characters. The sealed JSON takes at most 160 bytes with its padding, 484 characters once sealed. */
	public const MAX_LENGTH = 512;
	/** Version of the sealed content. */
	private const VERSION = 1;
	/** @var array<string, int> how many numbers the position of each backend has */
	private const POSITIONS = [self::NAME => 2, self::CONTENT => 3];

	/** @param ICrypto $crypto the instance's native authenticated encryption */
	public function __construct(private ICrypto $crypto) {
	}

	/**
	 * @param FileSearch $search the search
	 * @param string $backend {@see self::NAME} or {@see self::CONTENT}
	 * @param list<int>|null $position where it goes on, null at the end
	 * @return string|null the sealed cursor, null at the end
	 */
	public function issue(FileSearch $search, string $backend, ?array $position): ?string {
		return $position === null ? null : $this->crypto->encrypt(json_encode(['v' => self::VERSION, 's' => self::digest($search), 'b' => $backend, 'p' => $position], JSON_THROW_ON_ERROR));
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
		$position = is_array($data) ? ($data['p'] ?? null) : null;
		if (!is_array($position) || ($data['v'] ?? null) !== self::VERSION || !is_string($data['s'] ?? null) || !hash_equals(self::digest($search), $data['s'])
			|| !is_string($data['b'] ?? null) || !array_is_list($position) || count($position) !== (self::POSITIONS[$data['b']] ?? null)
			|| array_filter($position, static fn (mixed $number): bool => !is_int($number) || $number < 0) !== []) {
			throw new ToolFailure(SearchMessages::invalidCursor());
		}
		return [$data['b'], $position];
	}

	/** @param FileSearch $search the search @return string the fixed-size digest that binds a cursor to it */
	private static function digest(FileSearch $search): string {
		return hash('sha256', 'mcp.files_search.cursor.v' . self::VERSION . "\0" . json_encode([$search->userId, $search->query, $search->path, $search->match], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
