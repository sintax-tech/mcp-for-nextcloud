<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Alignment;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Shared ordered board selection for comparison and alignment. */
final class LabelBoardRequest {
	/** Most boards to compare or align against the reference. */
	public const MAX_TARGETS = 10;

	/** @param array<string,mixed> $arguments Validated tool arguments.
	 * @return array{int,list<int>} Exact reference and ordered distinct destinations. */
	public static function read(array $arguments): array {
		$source = $arguments['reference_board_id'];
		$targets = $arguments['board_ids'];
		if (count(array_unique($targets)) !== count($targets) || in_array($source, $targets, true)) {
			throw new ToolFailure(Translator::t('Use each destination board once and keep the reference board out of the destination list.'));
		}
		return [$source, $targets];
	}
}
