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
			'owner_name' => $board['ownerDisplayName']], ['title', 'owner', 'owner_name']);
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
		], ['title']);
	}

	/** @param array<string,mixed> $item Display-safe item. @return string Receipt label with board identity and marker name. */
	public static function receiptLabel(array $item): string {
		return $item['board']['title'] . ' (#' . $item['board']['id'] . ') — ' . $item['title'];
	}

	/** @param array<string,mixed> $plan Display-safe alignment proposal. @return string One confirmation for the batch. */
	public static function render(array $plan): string {
		$reference = $plan['reference'];
		$lines = [Translator::t('Align Deck labels to %1$s (#%2$s).', [self::name($reference['title']), (string)$reference['id']])];
		if ($plan['items'] === []) {
			$lines[] = Translator::t('There are no Deck label changes to apply.');
		}
		array_push($lines, ...BatchPlan::lines($plan, self::describe(...)));
		foreach ($plan['shared'] as $board) {
			$lines[] = Translator::t('- Shared board of %s.', [self::name($board['owner_name']) . ': ' . self::place($board)]);
		}
		$lines[] = '';
		foreach ($plan['not_changed'] as $id) {
			$lines[] = Translator::t('Board #%s will not be changed because it is unavailable for management.', [(string)$id]);
		}
		foreach ($plan['review'] as $review) {
			$label = $review['label'];
			$names = array_unique([$label['reference']['title'], ...array_column($label['matches'], 'title')]);
			$lines[] = '- ' . Translator::t('On %1$s, check similar label names: %2$s.', [
				self::place($review['board']), implode(', ', array_map(self::name(...), $names)),
			]);
		}
		if ($plan['not_changed'] !== [] || $plan['review'] !== []) {
			$lines[] = '';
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
		$label = self::name($item['title']);
		$place = self::place($board);
		return $item['before_color'] === null
			? Translator::t('On %1$s, create %2$s with color %3$s.', [$place, $label, PlanText::inline('#' . $item['color'])])
			: Translator::t('On %1$s, change %2$s (#%3$s) from %4$s to %5$s.', [
				$place, $label, (string)$item['label_id'], PlanText::inline('#' . $item['before_color']), PlanText::inline('#' . $item['color']),
			]);
	}

	/** @param array<string,mixed> $board Display-safe board. @return string Board name and ID in inert Markdown. */
	private static function place(array $board): string {
		return self::name($board['title']) . ' (#' . $board['id'] . ')';
	}

	/** @param array<string,mixed> $label Native reference label. @return string Refusal with the label identified. */
	public static function invalidReference(array $label): string {
		return Translator::t('Reference label %1$s (#%2$s) cannot be copied with its exact title and color.', [
			self::name(VisibleText::markControls($label['title'])), (string)$label['id'],
		]);
	}

	/** @param string $value Safe display name.
	 * @return string Escaped name, marking inexact card values. */
	private static function name(string $value): string {
		if (str_contains($value, VisibleText::MARKER) || !PlanText::isPlain($value) || mb_strlen($value) > PlanText::INLINE_MAX) {
			return PlanText::inexact(PlanText::inline($value));
		}
		return PlanText::identifier($value);
	}
}
