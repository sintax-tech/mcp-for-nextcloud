<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Says what moving a contact does: which contact, from where to where, the copy saved first and the order of the steps. */
final class MovePlanText {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan plan of contacts_move_contact
	 * @return string|null Markdown body, or null when the plan names no contact or address book
	 */
	public static function body(array $plan): ?string {
		$name = self::text($plan['before']['name'] ?? '');
		$source = self::text($plan['addressbook']['name'] ?? '');
		$target = self::text($plan['target_addressbook']['name'] ?? '');
		if ($name === '' || $source === '' || $target === '') {
			return null;
		}
		$lines = [Translator::t('Moving the contact %s from the address book %s to %s.',
			[PlanText::strong($name), PlanText::em($source), PlanText::em($target)])];
		$directory = self::text($plan['backup']['directory'] ?? '');
		if ($directory !== '') {
			$lines[] = Translator::t('A copy of the card is saved in %s before the move; if that copy fails, nothing is moved.', [PlanText::em($directory)]);
		}
		$consequence = self::text($plan['consequence'] ?? '');
		if ($consequence !== '') {
			$lines[] = PlanText::inline($consequence, 300);
		}
		return implode("\n", $lines);
	}

	/**
	 * @param mixed $value raw plan value
	 * @return string the trimmed text of a scalar, empty otherwise
	 */
	private static function text(mixed $value): string {
		return is_scalar($value) ? trim((string)$value) : '';
	}
}
