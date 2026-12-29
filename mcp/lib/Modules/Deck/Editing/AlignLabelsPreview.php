<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Editing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\BatchPlan;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Alignment\{LabelBoardRequest, LabelDifferences};
use OCA\Mcp\Modules\Deck\Integration\AlignmentBoards;
use OCA\Mcp\Modules\Deck\Labels\LabelInput;
use OCA\Mcp\Modules\Deck\Presentation\{AlignmentText, DeckRefusalMessages};

/** Preflights the entire alignment and signs ordered board and label facts. */
final class AlignLabelsPreview {
	/** Published write. */
	public const TOOL = 'deck_align_labels';

	/** @param AlignmentBoards $boards Native scoped catalogs. @param PlanState $signatures Caller-bound approvals. */
	public function __construct(private AlignmentBoards $boards, private PlanState $signatures) {}

	/** @param array<string,mixed> $arguments Board selection. @param string $actor Authenticated caller.
	 * @return array<string,mixed> Display-safe signed plan. */
	public function preview(array $arguments, string $actor): array {
		return $this->prepare($arguments, $actor)['plan'];
	}

	/** @param array<string,mixed> $arguments Board selection. @param string $actor Authenticated caller.
	 * @return array<string,mixed> The raw catalogs, approved items and safe plan. */
	public function prepare(array $arguments, string $actor): array {
		[$reference, $ids] = LabelBoardRequest::read($arguments);
		$source = $this->boards->read($actor, $reference, false)
			?? throw new ToolFailure(DeckRefusalMessages::errorNotFoundOrForbidden());
		$targets = $items = $skipped = $review = $visible = $shared = [];
		foreach ($ids as $id) {
			$target = $this->boards->read($actor, $id, true);
			if ($target === null) {
				$skipped[] = $id;
				continue;
			}
			$targets[$id] = $target;
			foreach (LabelDifferences::between($source['labels'], $target['labels']) as $diff) {
				if ($diff['status'] === 'similar') {
					$review[] = ['board_id' => $id, 'board' => AlignmentText::board($target), 'label' => AlignmentText::difference($diff)];
				}
				if (!in_array($diff['status'], ['missing', 'different_color'], true)) {
					continue;
				}
				$item = self::item($diff, $id);
				if (count($items) >= BatchPlan::MAX_ITEMS) {
					throw new ToolFailure(Translator::t('Alignment would change more than %s Deck labels. Select fewer boards.', [(string)BatchPlan::MAX_ITEMS]));
				}
				$items[] = $item;
				$visible[] = AlignmentText::item($item, $target);
				if ($target['board']['owner'] !== $actor) {
					$shared[$id] = AlignmentText::board($target);
				}
			}
		}
		$plan = BatchPlan::fields($visible) + [
			'reference' => AlignmentText::board($source), 'not_changed' => $skipped, 'review' => $review,
			'shared' => array_values($shared), 'requiresSharedConfirmation' => $shared !== [], 'untrusted_content' => true,
			PlanState::ARGUMENT => $this->signatures->of(self::TOOL, $actor, [$ids, $source, $targets, $items]),
		];
		return compact('source', 'targets', 'items', 'plan');
	}

	/** @param array<string,mixed> $diff Exact set difference. @param int $id Destination board.
	 * @return array<string,mixed> Validated native title and color. */
	private static function item(array $diff, int $id): array {
		$title = $diff['reference']['title'];
		try {
			$exact = LabelInput::title($title) === $title;
			$color = LabelInput::color($diff['reference']['color']);
		} catch (ArgumentValidationException) {
			$exact = false;
			$color = null;
		}
		if (!$exact || $color === null) {
			throw new ToolFailure(AlignmentText::invalidReference($diff['reference']));
		}
		return ['board_id' => $id, 'title' => $title, 'color' => $color,
			'before' => $diff['matches'][0] ?? null];
	}
}
