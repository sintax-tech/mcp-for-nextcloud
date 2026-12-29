<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Db\Answer;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\ResultsMessages;

/** Reduces native answers to presence and supported numeric choices before they leave Integration. */
final class SummaryAnswers {
	private const CHOICE_TYPES = ['multiple', 'multiple_unique', 'dropdown', 'linearscale'];

	/** @param SubmissionReads $reads Submission mapper boundary. */
	public function __construct(private SubmissionReads $reads) {}

	/**
	 * @param int $submissionId Admitted submission ID.
	 * @param array<int,array> $questions Active question map.
	 * @return array<int,array<int,true>> Answered question IDs and distinct choice values per submission.
	 */
	public function of(int $submissionId, array $questions): array {
		$items = [];
		$answers = $this->reads->answers($submissionId);
		if (count($answers) > 2000) {
			throw new ToolFailure(ResultsMessages::budget(true));
		}
		foreach ($answers as $answer) {
			if (!$answer instanceof Answer || (int)$answer->getSubmissionId() !== $submissionId) {
				throw new ToolFailure(ResultsMessages::structure());
			}
			$id = (int)$answer->getQuestionId();
			if (!isset($questions[$id])) {
				continue;
			}
			$text = $answer->getText();
			if ($answer->getFileId() === null && (!is_string($text) || trim($text) === '')) {
				continue;
			}
			$items[$id] ??= [];
			$type = $questions[$id]['type'];
			if (!is_string($text) || !in_array($type, self::CHOICE_TYPES, true)) {
				continue;
			}
			if ($type === 'linearscale') {
				if (preg_match('/^(?:[0-9]|10)$/D', $text) === 1) {
					$items[$id][(int)$text] = true;
				}
				continue;
			}
			// Native Forms stores the option label, not the option ID sent by the client.
			$choice = $questions[$id]['choiceLabels'][base64_encode($text)] ?? null;
			if ($choice !== null) {
				$items[$id][$choice] = true;
			}
		}
		return $items;
	}
}
