<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Deck\DueDates\CardDueDateView;

/** Confirmation and receipt text for the Deck archive and trash. */
final class DeckTrashText {
	/** @param array<string,mixed> $plan Visible item and board identities and approved effect.
	 * @param \DateTimeZone $zone Account timezone.
	 * @return string Human-readable approval. */
	public static function render(array $plan, \DateTimeZone $zone): string {
		$item = $plan['item'];
		$board = $plan['board'];
		$lines = [Translator::t('Restore %1$s %2$s (#%3$s) from the Deck trash.', [
			self::type($item['type']), PlanText::em($item['title']), (string)$item['id'],
		])];
		$lines[] = Translator::t('Deck board %1$s (#%2$s).', [PlanText::em($board['title']), (string)$board['id']]);
		if ($board['shared']) {
			$lines[] = Translator::t('Board owner: %1$s (%2$s).', [
				PlanText::inline($board['owner_name']), PlanText::inline($board['owner']),
			]);
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		if ($item['type'] === 'board') {
			$lines[] = Translator::t('Restoring this board gives people it was shared with access again.');
		} elseif ($item['type'] === 'stack') {
			$lines[] = Translator::t('The list returns with the cards it still contains.');
		}
		return implode("\n\n", [...$lines, self::deadline($plan['restore_until'], $zone, $plan['expired'] ?? false)]);
	}

	/** @param string $deadline UTC restoration deadline.
	 * @param \DateTimeZone $zone Account timezone.
	 * @param bool $expired Whether Deck can already purge the item.
	 * @return string Local deadline and cleanup warning. */
	public static function deadline(string $deadline, \DateTimeZone $zone, bool $expired): string {
		$display = self::formatDate($deadline, $zone);
		return $expired
			? Translator::t('The restoration deadline of %s has passed. Deck can permanently delete the item at any time.', [$display])
			: Translator::t('Restore by %s. Deck can permanently delete the item at any time after this deadline.', [$display]);
	}

	/** @param string $deadline Projected UTC deadline before deletion.
	 * @param \DateTimeZone $zone Account timezone.
	 * @return string Projected local deadline. */
	public static function projectedDeadline(string $deadline, \DateTimeZone $zone): string {
		return Translator::t('If deleted now, restore by %s. Deck can permanently delete the item at any time after this deadline.',
			[self::formatDate($deadline, $zone)]);
	}

	/** @param string $raw UTC deadline. @param \DateTimeZone $zone Account timezone.
	 * @return string Local date, time and offset. */
	private static function formatDate(string $raw, \DateTimeZone $zone): string {
		return CardDueDateView::formatPlan($raw, $zone, exactTime: true);
	}

	/** @param string $title Deleted list name. @param int $id Exact list ID.
	 * @return string Safe refusal for a card with a deleted parent. */
	public static function restoreListFirst(string $title, int $id): string {
		return Translator::t('Restore the list %1$s (#%2$s) first.', [PlanText::em($title), (string)$id]);
	}

	/** @param string $kind Exact native item type.
	 * @return string Localized item type for the plan. */
	private static function type(string $kind): string {
		return match ($kind) {
			'card' => Translator::t('card'),
			'stack' => Translator::t('list'),
			'board' => Translator::t('board'),
			default => PlanText::inline($kind),
		};
	}
}
