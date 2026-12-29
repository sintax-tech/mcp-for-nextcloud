<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\Text\VisibleText;

/** Escapes board and card labels and explains the exact membership effect. */
final class DeckMemberText {
	/** @param array<string,mixed> $data Display-safe payload.
	 * @return array<string,mixed> Standard MCP content and structured payload. */
	public static function result(array $data): array {
		return ToolResult::structured(ToolResult::encode($data), $data);
	}

	/** @param list<array{id:int,title:string}> $cards Raw assignment cards.
	 * @return list<array{id:int,title:string}> Display-safe cards. */
	public static function cards(array $cards): array {
		return array_map(static fn (array $card): array => VisibleText::fields($card, ['title']), $cards);
	}

	/** @param array<string,mixed> $board Authorized native listing.
	 * @return array<string,mixed> Safe projection. */
	public static function listing(array $board): array {
		$board['eligible_assignees'] = array_map(static fn (array $account): array => VisibleText::fields($account, ['display_name']),
			$board['eligible_assignees'] ?? []);
		return VisibleText::fields($board, ['title', 'owner_name']) + ['untrusted_content' => true];
	}

	/** @param array<string,mixed> $plan Raw signed plan.
	 * @return array<string,mixed> Safe projection with unchanged signature. */
	public static function plan(array $plan): array {
		$plan['assignments_removed'] = self::cards($plan['assignments_removed']);
		return VisibleText::fields($plan, ['title', 'owner_name']);
	}

	/** @param array<string,mixed> $plan Safe signed plan.
	 * @return string Readable confirmation details. */
	public static function render(array $plan): string {
		$member = $plan['member'];
		$lines = [Translator::t('Deck board %s. Access for %s (%s).', [
			PlanText::em($plan['title']), PlanText::inline($member['participant_id']), $member['type'],
		])];
		if ($plan['sends_notification']) {
			$lines[] = Translator::t('Deck sends a notification for the new access.');
		}
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		if ($plan['requested'] === null) {
			$lines[] = Translator::t('Remove this access entry.');
			if ($plan['assignments_removed'] !== []) {
				$lines[] = Translator::t('Deck removes this person from these cards: %s', [
					implode(', ', array_map(static fn (array $card): string => PlanText::inline($card['title'])
						. ' (#' . $card['id'] . ')', $plan['assignments_removed'])),
				]);
			}
			if ($plan['remaining_access'] !== []) {
				$lines[] = Translator::t('This person keeps access through a group or team.');
			}
		} else {
			$lines[] = Translator::t('Accounts reached by new or increased access: %s', [(string)$plan['audience_count']]);
			$lines[] = Translator::t('Permissions before: %s. Permissions after: %s.', [
				self::permissions($member['permissions']), self::permissions($plan['expected']),
			]);
			if ($plan['requested'] !== $plan['expected']) {
				$lines[] = Translator::t('Deck limits these permissions to what you may grant.');
			}
		}
		return implode("\n\n", $lines);
	}

	/** @param array<string,bool>|null $permissions Flags in canonical order.
	 * @return string Enabled permission keys for the plan. */
	private static function permissions(?array $permissions): string {
		return $permissions === null ? '—' : implode(', ', ['read', ...array_keys(array_filter($permissions))]);
	}
}
