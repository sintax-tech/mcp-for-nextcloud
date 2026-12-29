<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Alignment;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Modules\Deck\Integration\AlignmentBoards;
use OCA\Mcp\Modules\Deck\Presentation\{AlignmentText, DeckRefusalMessages};

/** Compares labels up to the caller's board READ and MCP scope. */
final class CompareLabelsHandler {
	/** @param AlignmentBoards $boards Scoped board catalogs. */
	public function __construct(private AlignmentBoards $boards) {}

	/** @param array<string,mixed> $arguments Board request. @param string $actor Authenticated caller.
	 * @return array<string,mixed> Exact ids and sanitized comparison facts. */
	public function execute(array $arguments, string $actor): array {
		[$reference, $targets] = LabelBoardRequest::read($arguments);
		$source = $this->boards->read($actor, $reference, false)
			?? throw new ToolFailure(DeckRefusalMessages::errorNotFoundOrForbidden());
		$comparisons = [];
		foreach ($targets as $id) {
			$target = $this->boards->read($actor, $id, false);
			$comparisons[] = $target === null ? ['board_id' => $id, 'status' => 'not_checked']
				: ['board' => AlignmentText::board($target), 'status' => 'checked',
					'labels' => array_map(AlignmentText::difference(...), LabelDifferences::between($source['labels'], $target['labels']))];
		}
		$data = ['reference' => AlignmentText::board($source), 'boards' => $comparisons, 'untrusted_content' => true];
		return ToolResult::structured(ToolResult::encode($data), $data);
	}
}
