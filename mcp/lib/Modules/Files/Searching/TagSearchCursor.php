<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;

/**
 * The opaque page cursor of files_search_by_tag: where the next native page starts, and the file listed last.
 *
 * The native rows are ordered by file ID, and one file can come in several rows (an administrator's search also joins
 * invisible tags with the same name). A file whose rows straddle two pages would be listed twice, so the next page
 * skips rows up to the file listed last. Only a listed file's ID is kept: a refused candidate is never named, not
 * even inside the cursor. The fingerprint binds the cursor to the actor, the tag and the folder it was issued for.
 */
final class TagSearchCursor {
	/** Version of the cursor format. */
	private const VERSION = 1;
	/** Longest cursor accepted, in characters. */
	public const MAX_LENGTH = 200;

	/**
	 * @param int $offset native row the next page starts at
	 * @param int $after ID of the file listed last so far, 0 when none was listed yet
	 * @param string $fingerprint fingerprint of the search the cursor belongs to
	 */
	public function __construct(
		public readonly int $offset,
		public readonly int $after,
		public readonly string $fingerprint,
	) {
	}

	/**
	 * @param string $userId actor
	 * @param string $tagId the resolved visible tag
	 * @param string $folder normalized folder the search runs in
	 * @return string the fingerprint of that search
	 */
	public static function fingerprint(string $userId, string $tagId, string $folder): string {
		return substr(hash('sha256', json_encode([$userId, $tagId, $folder], JSON_THROW_ON_ERROR)), 0, 32);
	}

	/** @return string the cursor as the tool hands it out: URL-safe base64 of a small JSON object */
	public function encode(): string {
		$json = json_encode(['v' => self::VERSION, 'o' => $this->offset, 'a' => $this->after, 'f' => $this->fingerprint], JSON_THROW_ON_ERROR);
		return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	}

	/**
	 * @param string|null $cursor the cursor the caller sent back, null for the first page
	 * @param string $fingerprint fingerprint of the current search
	 * @return self the decoded cursor, or the start of the search
	 * @throws ToolFailure when the cursor is malformed or belongs to another search
	 */
	public static function decode(?string $cursor, string $fingerprint): self {
		if ($cursor === null) {
			return new self(0, 0, $fingerprint);
		}
		$raw = strlen($cursor) <= self::MAX_LENGTH ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
		$data = is_string($raw) ? json_decode($raw, true) : null;
		if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION || !is_int($data['o'] ?? null) || $data['o'] < 0
			|| !is_int($data['a'] ?? null) || $data['a'] < 0 || !is_string($data['f'] ?? null)) {
			throw new ToolFailure(TaggingMessages::invalidCursor());
		}
		if (!hash_equals($fingerprint, $data['f'])) {
			throw new ToolFailure(TaggingMessages::foreignCursor());
		}
		return new self($data['o'], $data['a'], $data['f']);
	}
}
