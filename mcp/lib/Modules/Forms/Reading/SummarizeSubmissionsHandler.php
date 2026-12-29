<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Reading;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Modules\Forms\Integration\{ResultsAccess, ResultsSchema, SubmissionReads, SummaryAnswers};
use OCA\Mcp\Modules\Forms\Presentation\{FormsMessages, ResultsBudget, ResultsMessages};

/** Counts a bounded set of authorized submissions without projecting identities or answers. */
final class SummarizeSubmissionsHandler {
	private const MAX_SUBMISSIONS = 1000;
	private const PAGE = 50;

	/**
	 * @param GrantPolicy $policy MCP Results grant.
	 * @param ResultsAccess $access Native Results authorization.
	 * @param ResultsSchema $schema Active questions and sanitized option labels.
	 * @param SubmissionReads $reads Bounded native submission pages.
	 * @param SummaryAnswers $answers Presence and numeric choices only.
	 */
	public function __construct(private GrantPolicy $policy, private ResultsAccess $access, private ResultsSchema $schema,
		private SubmissionReads $reads, private SummaryAnswers $answers) {}

	/**
	 * @param array{form_id:int} $arguments Validated arguments.
	 * @param string $uid Authenticated actor.
	 * @return array MCP results with an explicit completeness indicator.
	 */
	public function handle(array $arguments, string $uid): array {
		try {
			return $this->policy->within($uid, function () use ($arguments, $uid): array {
				if (!$this->policy->granted($uid, 'forms', 'results')) {
					throw new ToolFailure(FormsMessages::notFound());
				}
				return $this->summarize($arguments['form_id'], $uid);
			});
		} catch (ToolFailure|PolicyUnavailable $error) {
			throw $error;
		} catch (\Throwable) {
			throw new ToolFailure(FormsMessages::unavailable());
		}
	}

	/**
	 * @param int $id Form ID.
	 * @param string $uid Authenticated actor.
	 * @return array MCP aggregate response, ordered by native question order and UTC date.
	 */
	private function summarize(int $id, string $uid): array {
		$this->access->full($uid, $id);
		$questions = $this->schema->summary($id);
		$byDay = $seen = [];
		$counts = [];
		$options = [];
		foreach ($questions as $questionId => $question) {
			if (in_array($question['type'], ['multiple', 'multiple_unique', 'dropdown'], true)) {
				$options[$questionId] = array_column($question['options'], null, 'id');
			}
		}
		$complete = false;
		for ($offset = 0; $offset < self::MAX_SUBMISSIONS; $offset += self::PAGE) {
			$page = $this->reads->allPage($id, self::PAGE, $offset);
			foreach ($page as $submission) {
				$submissionId = $submission['id'];
				if (isset($seen[$submissionId])) {
					throw new ToolFailure(ResultsMessages::stale());
				}
				$seen[$submissionId] = true;
				$day = gmdate('Y-m-d', $submission['timestamp']);
				$byDay[$day] = ($byDay[$day] ?? 0) + 1;
				foreach ($this->answers->of($submissionId, $questions) as $questionId => $choices) {
					$counts[$questionId]['answered'] = ($counts[$questionId]['answered'] ?? 0) + 1;
					foreach ($choices as $choice => $_) {
						if (isset($options[$questionId][$choice]) || ($questions[$questionId]['type'] === 'linearscale' && $choice <= 10)) {
							$counts[$questionId]['choices'][$choice] = ($counts[$questionId]['choices'][$choice] ?? 0) + 1;
						}
					}
				}
			}
			if (count($page) < self::PAGE) {
				$complete = true;
				break;
			}
		}
		if (!$complete) {
			$complete = $this->reads->allPage($id, 1, self::MAX_SUBMISSIONS) === [];
		}
		$this->access->full($uid, $id);
		$processed = count($seen);
		$rows = [];
		foreach ($questions as $questionId => $question) {
			$choices = $counts[$questionId]['choices'] ?? [];
			$answered = $counts[$questionId]['answered'] ?? 0;
			$row = ['questionId' => $questionId, 'type' => $question['type'], 'unanswered' => $processed - $answered];
			if (isset($options[$questionId])) {
				$row['choices'] = [];
				foreach ($options[$questionId] as $choice => $option) {
					$row['choices'][] = ['optionId' => $choice, 'text' => $option['text'], 'count' => $choices[$choice] ?? 0];
				}
			} elseif ($question['type'] === 'linearscale') {
				ksort($choices, SORT_NUMERIC);
				$row['choices'] = [];
				foreach ($choices as $value => $count) {
					$row['choices'][] = ['value' => $value, 'count' => $count];
				}
			}
			$rows[] = $row;
		}
		ksort($byDay);
		$result = ['formId' => $id, 'total' => $complete ? $processed : null, 'processed' => $processed,
			'complete' => $complete, 'submissionLimit' => self::MAX_SUBMISSIONS, 'timezone' => 'UTC', 'byDay' => (object)$byDay,
			'untrusted' => ['notice' => ResultsMessages::notice(), 'questions' => $rows]];
		if (strlen(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) > ResultsBudget::BYTES) {
			throw new ToolFailure(ResultsMessages::budget(true));
		}
		return ToolResult::json($result);
	}
}
