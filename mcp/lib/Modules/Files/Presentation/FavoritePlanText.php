<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Renders the current and desired personal favorite state, including no-ops, without implying a shared edit. */
final class FavoritePlanText {
	/** Static rendering only. */
	private function __construct() {}

	/** @param array<string,mixed> $plan favorite plan @return list<string>|null text lines, null for an incomplete plan */
	public static function set(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null || !is_bool($plan['favorite_now'] ?? null) || !is_bool($plan['favorite_after'] ?? null)) { return null; }
		$what = PlanFormatting::bold($path);
		$favorite = $plan['favorite_after'];
		$action = ($plan['nothing_to_do'] ?? false) === true
			? ($favorite ? Translator::t('Nothing to do: %s is already in your favorites.', [$what]) : Translator::t('Nothing to do: %s is not in your favorites.', [$what]))
			: ($favorite ? Translator::t('Add %s to your favorites.', [$what]) : Translator::t('Remove %s from your favorites.', [$what]));
		return [$action, '',
			'- ' . ($plan['favorite_now'] ? Translator::t('Favorite now: yes.') : Translator::t('Favorite now: no.')),
			'- ' . ($favorite ? Translator::t('Favorite after the change: yes.') : Translator::t('Favorite after the change: no.')),
			'- ' . FavoriteMessages::personalOnly()];
	}
}
