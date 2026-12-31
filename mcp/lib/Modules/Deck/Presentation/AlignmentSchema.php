<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Deck\Alignment\LabelBoardRequest;
use OCA\Mcp\Modules\Deck\Editing\AlignLabelsPreview;
use OCA\Mcp\Modules\Deck\Integration\LabelAlignmentApi;

/** Declares the focused cross-board label operations and their shared board selection. */
final class AlignmentSchema {
	/** @param bool $write Whether to describe confirmed alignment. @return ToolDefinition Tool definition. */
	public static function tool(bool $write): ToolDefinition {
		$fields = [
			'reference_board_id' => DeckSchema::integer('Deck board used as the reference.', 1),
			'board_ids' => ['type' => 'array', 'items' => DeckSchema::integer('Destination Deck board ID.', 1),
				'description' => 'Distinct board IDs other than the reference, in the requested order.',
				'minItems' => 1, 'maxItems' => LabelBoardRequest::MAX_TARGETS],
		];
		if ($write) {
			$fields += [PlanState::ARGUMENT => PlanState::property(), 'confirm_shared' => DeckSchema::confirmShared()];
		}
		return new ToolDefinition($write ? AlignLabelsPreview::TOOL : 'deck_compare_labels', 'deck', $write ? 'labels' : 'read',
			$write ? 'Align up to 30 labels on Deck boards you manage. Create missing exact names and fix colors for exact matches. Review the plan, then repeat with confirm:true and plan_state, and confirm_shared:true for a board you do not own.'
				: 'Compare labels of a Deck reference board with up to 10 boards. Reports exact matches, differing colors, missing labels, similar names and extra labels.',
			DeckSchema::schema($fields, ['reference_board_id', 'board_ids']), 'deck',
			requires: [$write ? LabelAlignmentApi::ALIGN : LabelAlignmentApi::COMPARE]);
	}
}
