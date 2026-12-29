<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Confirmation and receipt text for the Deck archive and trash. */
final class DeckTrashText {
	/** @param array<string,mixed> $plan Visible item and board identities and approved effect. */
	public static function render(array $plan): string {
		$item = $plan['item'];
		$board = $plan['board'];
		$lines = [Translator::t('Restore %1$s %2$s (#%3$s) from the Deck trash.', [
			self::type($item['type']), PlanText::em($item['title']), (string)$item['id'],
		])];
		if ($board['shared']) {
			$lines[] = Translator::t('Deck board %1$s (#%2$s).', [PlanText::em($board['title']), (string)$board['id']]);
			$lines[] = Translator::t('Board owner: %1$s (%2$s).', [
				PlanText::inline($board['owner_name']), PlanText::inline($board['owner']),
			]);
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		if (isset($plan['restore_stack_first'])) {
			$stack = $plan['restore_stack_first'];
			$lines[] = Translator::t('Restore the list %1$s (#%2$s) first.', [PlanText::em($stack['title']), (string)$stack['id']]);
		}
		return implode("\n\n", [...$lines, self::deadline($plan['restore_until'])]);
	}

	/** @param string $deadline ISO 8601 timestamp. */
	public static function deadline(string $deadline): string {
		return Translator::t('Restore by %s. Deck can permanently delete the item at any time after this deadline.', [PlanText::inline($deadline)]);
	}

	/** @param string $deadline Projected ISO 8601 timestamp, calculated before deletion. */
	public static function projectedDeadline(string $deadline): string {
		return Translator::t('If deleted now, restore by %s. Deck can permanently delete the item at any time after this deadline.', [PlanText::inline($deadline)]);
	}

	/** @param string $kind Exact native item type. */
	private static function type(string $kind): string {
		return match ($kind) {
			'card' => Translator::t('card'),
			'stack' => Translator::t('list'),
			'board' => Translator::t('board'),
			default => PlanText::inline($kind),
		};
	}
}
