<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;

/** Presents approved label changes with inert names and stable board and label ids. */
final class AlignmentText {
	/** @param array<string,mixed> $state Native board snapshot. @return array<string,mixed> Safe board identity. */
	public static function board(array $state): array {
		$board = $state['board'];
		return VisibleText::fields(['id' => $state['boardId'], 'title' => $board['name'], 'owner' => $board['owner'],
			'owner_name' => $board['ownerDisplayName'], 'inexact' => VisibleText::markControls($board['name']) !== $board['name']], ['title', 'owner_name']);
	}

	/** @param array<string,mixed> $diff A raw comparison. @return array<string,mixed> Safe comparisons with exact handles. */
	public static function difference(array $diff): array {
		$label = static fn (array $row): array => VisibleText::fields($row, ['title']);
		$diff['reference'] = $diff['reference'] === null ? null : $label($diff['reference']);
		$diff['matches'] = array_map($label, $diff['matches']);
		return $diff;
	}

	/** @param array<string,mixed> $item Raw approved item. @param array<string,mixed> $target Authorized destination.
	 * @return array<string,mixed> Proposed change for the plan. */
	public static function item(array $item, array $target): array {
		return VisibleText::fields([
			'title' => $item['title'], 'color' => $item['color'], 'before_color' => $item['before']['color'] ?? null,
			'label_id' => $item['before']['id'] ?? null, 'board' => self::board($target),
			'inexact' => VisibleText::markControls($item['title']) !== $item['title'],
		], ['title']);
	}

	/** @param array<string,mixed> $item Display-safe item. @return string Receipt label with board identity and marker name. */
	public static function receiptLabel(array $item): string {
		return $item['board']['title'] . ' (#' . $item['board']['id'] . ') — ' . $item['title'];
	}

	/** @param array<string,mixed> $plan Display-safe alignment proposal. @return string One confirmation for the batch. */
	public static function render(array $plan): string {
		$reference = $plan['reference'];
		$lines = [Translator::t('Align Deck labels to %1$s (#%2$s).', [self::name($reference['title'], $reference['inexact']), (string)$reference['id']])];
		if ($plan['items'] === []) {
			$lines[] = Translator::t('There are no Deck label changes to apply.');
		}
		array_push($lines, ...BatchPlan::lines($plan, self::describe(...)));
		foreach ($plan['not_changed'] as $id) {
			$lines[] = Translator::t('Board #%s will not be changed because it is unavailable for management.', [(string)$id]);
		}
		if ($plan['review'] !== []) {
			$lines[] = Translator::t('Similar label names left for review: %s.', [(string)count($plan['review'])]);
		}
		$lines[] = Translator::t('Existing card labels stay assigned. Extra and similar names are kept.');
		$lines[] = BatchMessages::notAtomic();
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		return implode("\n", $lines);
	}

	/** @param array<string,mixed> $item Visible item. @return string Inert item names and proposed colors. */
	private static function describe(array $item): string {
		$board = $item['board'];
		$label = self::name($item['title'], $item['inexact']);
		$place = self::name($board['title'], $board['inexact']) . ' (#' . $board['id'] . ')';
		return $item['before_color'] === null
			? Translator::t('On %1$s, create %2$s with color %3$s.', [$place, $label, PlanText::inline('#' . $item['color'])])
			: Translator::t('On %1$s, change %2$s (#%3$s) from %4$s to %5$s.', [
				$place, $label, (string)$item['label_id'], PlanText::inline('#' . $item['before_color']), PlanText::inline('#' . $item['color']),
			]);
	}

	/** @param string $value Safe display name. @param bool $marked Whether any hidden characters were replaced.
	 * @return string Escaped name, marking inexact card values. */
	private static function name(string $value, bool $marked): string {
		if ($marked || !PlanText::isPlain($value) || mb_strlen($value) > PlanText::INLINE_MAX) {
			return PlanText::inexact(PlanText::inline($value));
		}
		return PlanText::identifier($value);
	}
}
