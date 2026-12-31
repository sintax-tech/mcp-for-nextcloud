<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{BoardMapper, LabelMapper};
use OCA\Deck\Service\{BoardService, CardService, LabelService, PermissionService};

/** Detects the native operations used by each cross-board label tool. */
final class LabelAlignmentApi {
	/** Read-only comparison. */
	public const COMPARE = 'deck.label-compare';
	/** Managed label updates. */
	public const ALIGN = 'deck.label-align';

	/** Static probe holder. */
	private function __construct() {}

	/** @param bool $write Whether to require the existing label write path.
	 * @param callable(string,string):bool $probe Native method check.
	 * @return bool Whether the selected operations exist. */
	public static function supports(bool $write, callable $probe): bool {
		$read = [BoardMapper::class => ['findAllForUser'], BoardService::class => ['setUserId'],
			LabelMapper::class => ['findAll'], PermissionService::class => ['checkPermission']];
		$effects = [LabelService::class => ['create', 'update', 'delete'], CardService::class => ['assignLabel']];
		if ($write && (!$probe(LabelMapper::class, 'findBoardId') || !$probe(LabelMapper::class, 'findAssignedLabelsForBoard')
			|| !$probe(BoardService::class, 'findAll'))) {
			return false;
		}
		foreach ($read + ($write ? $effects : []) as $class => $methods) {
			foreach ($methods as $method) {
				if (!$probe($class, $method)) {
					return false;
				}
			}
		}
		return true;
	}
}
