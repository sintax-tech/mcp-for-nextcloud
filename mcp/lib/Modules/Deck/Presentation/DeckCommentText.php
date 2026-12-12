<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Keeps comment text as untrusted data and renders the audience and mentions of a publication. */
final class DeckCommentText {
	/** @param string $text Comment text or a user-controlled identifier or label.
	 * @return string UTF-8 data without control and direction-override characters, keeping ordinary line breaks and tabs. */
	public static function clean(string $text): string {
		return preg_replace('/(?![\t\r\n])[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', mb_scrub($text, 'UTF-8')) ?? '';
	}

	/** @param array<string,mixed> $comment Whitelisted comment data.
	 * @return array<string,mixed> Comment content and labels neutralized for the response. */
	public static function comment(array $comment): array {
		$comment['message'] = VisibleText::markControls($comment['message'], multiline: true);
		$comment['author']['display_name'] = VisibleText::markControls($comment['author']['display_name']);
		$comment['mentions'] = array_map(static function (array $mention): array {
			return isset($mention['display_name'])
				? array_replace($mention, ['display_name' => VisibleText::markControls($mention['display_name'])]) : $mention;
		}, $comment['mentions']);
		return $comment;
	}

	/** @param array<string,mixed> $plan Signed plan. @return array<string,mixed> Plan with its display title marked. */
	public static function displayPlan(array $plan): array {
		$plan['board'] = VisibleText::fields($plan['board'], ['title']);
		return $plan;
	}

	/** @param array<string,mixed> $plan Signed comment plan.
	 * @return string Markdown with inert message, board and account values. */
	public static function plan(array $plan): string {
		$accounts = static fn (array $entries): string => implode(', ', array_map(
			static fn (array $entry): string => PlanText::quoted($entry['id']) . ' (' . PlanText::inline($entry['type']) . ')',
			$entries,
		));
		$lines = [
			Translator::t('Post a comment on Deck card %1$s in %2$s.', [(string)$plan['card_id'], PlanText::quoted($plan['board']['title'])]),
			Translator::t('Comment: %s', [PlanText::quoted($plan['message'])]),
			Translator::t('Visible to the board owner and members, including members of shared groups and teams: %s', [$accounts($plan['board']['members'])]),
		];
		if ($plan['reply_to'] !== null) {
			$lines[] = Translator::t('Reply to comment %s.', [(string)$plan['reply_to']]);
		}
		if ($plan['mentions'] !== []) {
			$lines[] = Translator::t('Mentions in the comment: %s', [$accounts($plan['mentions'])]);
			// Review this warning before DeckCapabilities admits a release that sends mention notifications.
			$lines[] = Translator::t('This Deck version will not notify the mentioned accounts; tell them another way if needed.');
		}
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('This board belongs to someone else. Include confirm_shared:true after the user approves.');
		}
		return implode("\n\n", $lines);
	}

	/** @return string Recovery guidance available with the write grant alone. */
	public static function unconfirmed(): string {
		return Translator::t("Could not confirm whether Deck saved this change; check the card's comments in Deck before trying again.");
	}
}
