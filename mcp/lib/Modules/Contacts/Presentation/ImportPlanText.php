<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Says what an import replaces besides the fields a person reads, and the copy saved first. */
final class ImportPlanText {
	/** Longest list of property names. */
	private const MAX = 300;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan plan of contacts_import_contact
	 * @return list<string> Markdown lines, none for a new contact
	 */
	public static function lines(array $plan): array {
		if (($plan['import'] ?? null) !== 'update') {
			return [];
		}
		$changes = is_array($plan['changed_properties'] ?? null) ? $plan['changed_properties'] : [];
		$lines = [Translator::t('The vCard sent replaces the whole contact.')];
		foreach ([
			'added' => Translator::t('Properties added'),
			'changed' => Translator::t('Properties changed'),
			'removed' => Translator::t('Properties removed'),
		] as $kind => $label) {
			$names = array_filter((array)($changes[$kind] ?? []), is_string(...));
			if ($names !== []) {
				$lines[] = '- ' . $label . ': ' . PlanText::inline(implode(', ', $names), self::MAX);
			}
		}
		$directory = $plan['backup']['directory'] ?? '';
		if (is_string($directory) && $directory !== '') {
			$lines[] = Translator::t('A copy of the current card is saved in %s before the import; if that copy fails, nothing is changed.', [PlanText::em($directory)]);
		}
		return $lines;
	}
}
