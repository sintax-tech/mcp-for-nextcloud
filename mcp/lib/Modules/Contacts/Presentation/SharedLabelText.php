<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Says which other entries of the contact change their label, because the card stores one label for all of them. */
final class SharedLabelText {
	/** Longest text of one value. */
	private const MAX = 200;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param mixed $changes `shared_labels` of the plan of an edit
	 * @return list<string> one Markdown line for every entry
	 */
	public static function lines(mixed $changes): array {
		$lines = [];
		foreach (is_array($changes) ? $changes : [] as $change) {
			if (is_array($change)) {
				$lines[] = '- ' . Translator::t('Label of %s, stored together with the one being edited: %s → %s', [
					self::text($change['value'] ?? '') ?: self::text($change['property'] ?? ''),
					self::text($change['before'] ?? '') ?: Translator::t('empty'),
					self::text($change['after'] ?? '') ?: Translator::t('empty'),
				]);
			}
		}
		return $lines;
	}

	/**
	 * @param mixed $value raw plan value
	 * @return string the value as inert Markdown on one line, empty when there is none
	 */
	private static function text(mixed $value): string {
		$text = is_scalar($value) ? trim((string)$value) : '';
		return $text === '' ? '' : PlanText::inline($text, self::MAX);
	}
}
