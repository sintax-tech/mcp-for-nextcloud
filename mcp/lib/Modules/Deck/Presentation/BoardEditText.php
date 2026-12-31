<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Deck\Organization\BoardEditPlan;
use OCA\Mcp\Platform\Text\VisibleText;

/** Readable approval and receipt fields for board and list edits. */
final class BoardEditText {
	/** @param array<string,mixed> $board Approved native board. @return array<string,mixed> Display-safe board. */
	public static function board(array $board): array {
		return VisibleText::fields(array_intersect_key($board, array_fill_keys(['id', 'title', 'color', 'owner', 'owner_name', 'archived'], true)),
			['title', 'owner_name']);
	}

	/** @param list<array<string,mixed>> $lists Native ordered entries. @return list<array<string,mixed>> Safe titles and exact IDs. */
	public static function lists(array $lists): array {
		return array_map(static fn (array $list): array => VisibleText::fields($list, ['title']), $lists);
	}

	/** @param array<string,mixed> $plan Signed approved state. @return array<string,mixed> Safe values for the confirmation. */
	public static function plan(array $plan): array {
		foreach (['before', 'after'] as $key) {
			$plan[$key] = $plan['action'] === BoardEditPlan::REORDER ? self::lists($plan[$key]) : VisibleText::fields($plan[$key], ['title']);
		}
		return $plan;
	}

	/** @param string $tool Exact tool. @param array<string,mixed> $plan Display-safe confirmation. @return string Readable board, current state and intended state. */
	public static function render(string $tool, array $plan): string {
		$board = $plan['board'];
		$lines = [Translator::t('Deck board %1$s (#%2$s).', [PlanText::em($board['title']), (string)$board['id']]),
			Translator::t('Board owner: %1$s (%2$s).', [PlanText::inline($board['owner_name']), PlanText::inline($board['owner'])]),
			Translator::t('Before: %s', [self::state($tool, $plan['before'])]),
			Translator::t('After: %s', [self::state($tool, $plan['after'])]),
		];
		if ($tool === BoardEditPlan::ARCHIVE) {
			$lines[] = Translator::t('This changes the board for all members.');
		}
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		return implode("\n\n", $lines);
	}

	/** @param string $tool Exact tool. @param array<string,mixed> $state One side of the change.
	 * @return string Escaped labels in native list order. */
	private static function state(string $tool, array $state): string {
		$list = static fn (array $row): string => PlanText::inline($row['title']) . ' (#' . (int)$row['id'] . ')';
		return match ($tool) {
			BoardEditPlan::EDIT_BOARD => PlanText::inline($state['title']) . ' (#' . PlanText::inline($state['color']) . ')',
			BoardEditPlan::EDIT_LIST => $list($state),
			BoardEditPlan::ARCHIVE => $state['archived'] ? Translator::t('Board archived') : Translator::t('Board active'),
			default => implode(' → ', array_map($list, $state)),
		};
	}
}
