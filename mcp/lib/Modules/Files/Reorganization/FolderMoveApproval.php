<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;

/**
 * What the person approved for the folders of one run, asked again under the exclusive lock of each move.
 *
 * It also holds the ceiling of items the locked checks of the whole run share.
 */
final class FolderMoveApproval {
	/** Items the locked checks may still read. */
	private int $left = ReorganizationLimits::NODES;

	/**
	 * @param array<int, string> $states `empty` or `clean` of each approved folder, by file id
	 * @param list<string> $tags excluded tags at the approval, from {@see self::tagsOf()}
	 */
	public function __construct(private array $states, private array $tags) {
	}

	/** @param FilesAccessGuard|null $guard visibility policy @return list<string> ids of the excluded tags, in a fixed order */
	public static function tagsOf(?FilesAccessGuard $guard): array {
		$tags = array_map('strval', $guard?->getHiddenTagIds() ?? []);
		sort($tags);
		return $tags;
	}

	/** @param int $id folder id @return bool whether the approved plan checked this folder */
	public function covers(int $id): bool {
		return isset($this->states[$id]);
	}

	/**
	 * @param int $id folder id
	 * @param FolderContent $content what the locked check found
	 * @param FilesAccessGuard|null $guard visibility policy, read under the same lock
	 * @return bool whether that is still what was approved
	 */
	public function accepts(int $id, FolderContent $content, ?FilesAccessGuard $guard): bool {
		return ($this->states[$id] ?? null) === $content->state() && self::tagsOf($guard) === $this->tags;
	}

	/** @return int items the next locked check may read */
	public function left(): int {
		return $this->left;
	}

	/** @param int $items items a locked check read @return void */
	public function spend(int $items): void {
		$this->left = max(0, $this->left - $items);
	}
}
