<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCP\ITagManager;
use OCP\ITags;
use Throwable;

/**
 * The actor's own favorites, read natively once per request: ITagManager::load('files', [], false, actor) and
 * ITags::getFavorites(), as the Files app reads them, never another user's (the owner of a share included).
 *
 * When Nextcloud cannot tell (no tag store for the actor, getFavorites() answering false, an exception), the state is
 * unknown (null), never "not a favorite". Both pins log and answer an empty list for one internal failure (the favorite
 * category missing after the user is known to have it); that case cannot be told apart from having no favorites.
 */
final class FavoriteSet {
	/** @var array<string,list<int>|null> favorite file IDs per actor read in this request, null when unknown */
	private array $known = [];

	/** @param ITagManager $tags the native per-user tag store */
	public function __construct(private ITagManager $tags) {
	}

	/**
	 * @param string $userId actor
	 * @return list<int>|null the actor's favorite file IDs, null when Nextcloud cannot tell
	 */
	public function ids(string $userId): ?array {
		if (!array_key_exists($userId, $this->known)) {
			$this->known[$userId] = $this->read($userId);
		}
		return $this->known[$userId];
	}

	/**
	 * @param string $userId actor
	 * @param int $fileId file or folder ID
	 * @return bool|null whether the actor has it as a favorite, null when Nextcloud cannot tell
	 */
	public function isFavorite(string $userId, int $fileId): ?bool {
		$ids = $this->ids($userId);
		return $ids === null ? null : in_array($fileId, $ids, true);
	}

	/**
	 * @param string $userId actor whose favorites changed
	 * @return void the next question reads them again
	 */
	public function forget(string $userId): void {
		unset($this->known[$userId]);
	}

	/**
	 * @param string $userId actor
	 * @return list<int>|null the native answer, null when there is none
	 */
	private function read(string $userId): ?array {
		try {
			$tags = $this->tags->load('files', [], false, $userId);
			$ids = $tags instanceof ITags ? $tags->getFavorites() : false;
		} catch (Throwable) {
			return null;
		}
		return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : null;
	}
}
