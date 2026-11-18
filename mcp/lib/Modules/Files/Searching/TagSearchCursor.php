<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCP\Security\ICrypto;
use Throwable;

/**
 * The page cursor of files_search_by_tag: where the next native window starts, and the file listed last.
 *
 * The native rows are ordered by file ID, and one file can come in several rows (an administrator's search also joins
 * invisible tags with the same name). A file whose rows straddle two windows would be listed twice, so the next page
 * skips rows up to the file listed last. The position tells how many native rows came before, refused ones included,
 * so the cursor is sealed with the instance's native authenticated encryption (ICrypto: AES-CBC then HMAC-SHA512, with
 * keys derived from the instance secret): a client can neither read the position nor change it, nor move a cursor to
 * another actor, tag or folder. The search is sealed as a fixed-size digest, not as its folder path, so every cursor
 * fits {@see self::MAX_LENGTH} whatever the path or names. Any cursor that does not open, or opens for another search,
 * gets one generic refusal.
 */
final class TagSearchCursor {
	/** Version of the sealed content. */
	private const VERSION = 1;
	/**
	 * Longest cursor accepted, in characters. The sealed JSON is at most 126 bytes (version, a 64-character digest and
	 * two integers up to PHP_INT_MAX), 128 once padded to the AES block, so the native `hex|iv|hmac|3` form takes at
	 * most 256 + 1 + 32 + 1 + 128 + 2 = 420 characters.
	 */
	public const MAX_LENGTH = 512;

	/** @param ICrypto $crypto the instance's native authenticated encryption */
	public function __construct(private ICrypto $crypto) {
	}

	/**
	 * @param string $userId actor
	 * @param string $tagId the resolved visible tag
	 * @param string $folder normalized folder the search runs in
	 * @param int $offset native row the next window starts at
	 * @param int $after ID of the file listed last so far, 0 when none was listed yet
	 * @return string the sealed cursor
	 */
	public function issue(string $userId, string $tagId, string $folder, int $offset, int $after): string {
		return $this->crypto->encrypt(json_encode(['v' => self::VERSION, 's' => self::search($userId, $tagId, $folder), 'o' => $offset, 'a' => $after],
			JSON_THROW_ON_ERROR));
	}

	/**
	 * @param string $userId actor
	 * @param string $tagId the resolved visible tag
	 * @param string $folder normalized folder the search runs in
	 * @return string the fixed-size digest that binds a cursor to that search
	 */
	private static function search(string $userId, string $tagId, string $folder): string {
		return hash('sha256', 'mcp.files_search_by_tag.cursor.v' . self::VERSION . "\0" . json_encode([$userId, $tagId, $folder], JSON_THROW_ON_ERROR));
	}

	/**
	 * @param string|null $cursor the cursor the caller sent back, null for the first page
	 * @param string $userId actor
	 * @param string $tagId the resolved visible tag
	 * @param string $folder normalized folder the search runs in
	 * @return array{offset:int,after:int} where the window starts and the file listed last
	 * @throws ToolFailure the generic cursor refusal when it does not open or belongs to another search
	 */
	public function read(?string $cursor, string $userId, string $tagId, string $folder): array {
		if ($cursor === null) {
			return ['offset' => 0, 'after' => 0];
		}
		try {
			$data = strlen($cursor) <= self::MAX_LENGTH ? json_decode($this->crypto->decrypt($cursor), true) : null;
		} catch (Throwable) {
			$data = null;
		}
		if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION || !is_string($data['s'] ?? null)
			|| !hash_equals(self::search($userId, $tagId, $folder), $data['s'])
			|| !is_int($data['o'] ?? null) || $data['o'] < 0 || !is_int($data['a'] ?? null) || $data['a'] < 0) {
			throw new ToolFailure(TaggingMessages::invalidCursor());
		}
		return ['offset' => $data['o'], 'after' => $data['a']];
	}
}
