<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Db\Answer;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\{ResultsBudget, ResultsMessages};

/** Reduces native answers to presence and supported numeric choices before they leave Integration. */
final class SummaryAnswers {
	private const CHOICE_TYPES = ['multiple', 'multiple_unique', 'dropdown', 'linearscale'];

	/** @param SubmissionReads $reads Submission mapper boundary. */
	public function __construct(private SubmissionReads $reads) {}

	/**
	 * @param list<int> $ids Admitted submission IDs.
	 * @param array<int,array> $questions Active question map.
	 * @return iterable<array> Per-submission presence, choices and unmatched counts.
	 */
	public function of(array $ids, array $questions): iterable {
		foreach ($this->reads->answerGroups($ids) as $answers) {
			yield $this->reduce($answers, $questions);
		}
	}

	/**
	 * @param list<Answer> $answers Identity-checked native answers.
	 * @param array<int,array> $questions Active question map.
	 * @return array<int,array{choices:array<int,true>,unmatched:int}> Answered questions and aggregates.
	 */
	private function reduce(array $answers, array $questions): array {
		$items = [];
		if (count($answers) > ResultsBudget::ANSWERS) {
			throw new ToolFailure(ResultsMessages::summaryBudget());
		}
		foreach ($answers as $answer) {
			$id = (int)$answer->getQuestionId();
			if (!isset($questions[$id]) || $questions[$id]['type'] === 'file') {
				continue;
			}
			if ($answer->getFileId() !== null) {
				// A converted upload remains an answer, but never contributes its name to aggregates.
				$items[$id] ??= ['choices' => [], 'unmatched' => 0];
				continue;
			}
			$text = $answer->getText();
			if (!is_string($text) || trim($text) === '') {
				continue;
			}
			$items[$id] ??= ['choices' => [], 'unmatched' => 0];
			$type = $questions[$id]['type'];
			if (!in_array($type, self::CHOICE_TYPES, true)) {
				continue;
			}
			if ($type === 'linearscale') {
				if (preg_match('/^(?:[0-9]|10)$/D', $text) === 1) {
					$items[$id]['choices'][(int)$text] = true;
				} else {
					$items[$id]['unmatched']++;
				}
				continue;
			}
			// Native Forms stores the option label, not the option ID sent by the client.
			$choice = $questions[$id]['choiceLabels'][base64_encode($text)] ?? null;
			if ($choice === null) {
				$items[$id]['unmatched']++;
			} else {
				$items[$id]['choices'][$choice] = true;
			}
		}
		return $items;
	}
}
