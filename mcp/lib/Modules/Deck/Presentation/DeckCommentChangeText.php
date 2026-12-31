<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;

/** Marks comment text for the model and renders the approved change as inert Markdown. */
final class DeckCommentChangeText {
	/** @param array<string,mixed> $plan Signed raw change.
	 * @return array<string,mixed> Display-only text with controls marked. */
	public static function display(array $plan): array {
		$plan = DeckCommentText::displayPlan($plan);
		foreach (['before_message', 'message'] as $field) {
			if ($plan[$field] !== null) {
				$plan[$field] = VisibleText::markControls($plan[$field], multiline: true);
			}
		}
		return $plan;
	}

	/** @param array<string,mixed> $plan Display-only change.
	 * @return string Comment plan, including the native consequences. */
	public static function render(array $plan): string {
		$target = [(string)$plan['comment_id'], (string)$plan['card_id'], PlanText::quoted($plan['board']['title'])];
		if ($plan['message'] === null) {
			$lines = [
				Translator::t('Permanently delete comment %1$s on Deck card %2$s in %3$s.', $target),
				Translator::t('Comment: %s', [PlanText::quoted($plan['before_message'])]),
				Translator::t('Replies remain on the card. The deleted comment cannot be recovered.'),
			];
		} else {
			$lines = [
				Translator::t('Edit comment %1$s on Deck card %2$s in %3$s.', $target),
				Translator::t('Previous comment: %s', [PlanText::quoted($plan['before_message'])]),
				Translator::t('Updated comment: %s', [PlanText::quoted($plan['message'])]),
			];
			if ($plan['mentions'] !== []) {
				$mentions = array_map(static fn (array $mention): string => PlanText::quoted($mention['id']), $plan['mentions']);
				$lines[] = Translator::t('Mentions in the comment: %s', [implode(', ', $mentions)]);
				$lines[] = Translator::t('This Deck version will not notify the mentioned accounts; tell them another way if needed.');
			}
		}
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('This board belongs to someone else. Include confirm_shared:true after the user approves.');
		}
		return implode("\n\n", $lines);
	}
}
