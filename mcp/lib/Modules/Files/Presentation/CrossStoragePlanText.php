<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Renders measured cross-storage consequences without claiming continuity or zero for unknown metadata. */
final class CrossStoragePlanText {
	/** @param array<string,mixed> $plan one cross-storage item @return list<string> warnings and measured metadata */
	public static function lines(array $plan): array {
		$lines = [];
		foreach ((array)($plan['warnings'] ?? []) as $warning) {
			if (is_string($warning)) {
				$lines[] = '- ' . $warning;
			}
		}
		$labels = [
			'versions' => Translator::t('Earlier versions'),
			'sharesByActor' => Translator::t('Shares created by you (user, group, link and Talk room)'),
			'comments' => Translator::t('Comments'),
			'visibleTags' => Translator::t('Visible tags'),
			'favorite' => Translator::t('Your favorite'),
		];
		foreach ($labels as $key => $label) {
			$value = $plan['metadataBefore'][$key] ?? null;
			$readable = match (true) {
				is_bool($value) => $value ? Translator::t('Yes') : Translator::t('No'),
				is_int($value) => (string)$value,
				default => Translator::t('Could not be read'),
			};
			$lines[] = '- ' . $label . ': ' . $readable;
		}
		return $lines;
	}
}
