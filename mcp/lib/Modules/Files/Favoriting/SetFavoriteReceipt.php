<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Favoriting;

use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;

/** Distinguishes no-op, observed effect, observed old state and uncertainty after one personal favorite attempt. */
final class SetFavoriteReceipt {
	/** @param FavoriteSet $favorites freshly invalidated actor cache */
	public function __construct(private FavoriteSet $favorites) {}

	/**
	 * A true acknowledgment proves the native attempt succeeded even if its read-back fails. An exception or false
	 * acknowledgment proves no absence of effect: the final native state decides, or changed stays null if unknown.
	 *
	 * @param string $uid actor
	 * @param array{file_id:int,path:string,favorite:bool,now:bool,noop:bool} $built approved plan
	 * @param bool|null $acknowledged native return true, false/exception, or null for no-op
	 * @return array<string,mixed> outcome, changed, path, requested_favorite, favorite and verified; safe error if unconfirmed
	 */
	public function after(string $uid, array $built, ?bool $acknowledged): array {
		$now = $acknowledged === null ? $built['now'] : $this->favorites->isFavorite($uid, $built['file_id']);
		$changed = $acknowledged === null ? false : ($now === null ? ($acknowledged ? true : null) : $now === $built['favorite']);
		$outcome = $acknowledged === null ? 'nothing_to_do' : ($changed === null ? 'uncertain' : ($changed ? 'changed' : 'not_changed'));
		$result = ['outcome' => $outcome, 'changed' => $changed, 'path' => $built['path'], 'requested_favorite' => $built['favorite'],
			'favorite' => $now, 'verified' => $now !== null && $now === $built['favorite']];
		if ($acknowledged !== null && (!$result['verified'] || !$acknowledged)) {
			$result['message'] = $now === null ? FavoriteMessages::writeUncertain() : FavoriteMessages::readBack();
		}
		return $result;
	}
}
