<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{AclMapper, BoardMapper, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService, StackService};

/** Native API dependencies of each board management tool. */
final class BoardEditApi {
	/** @var array<string,list<string>> Tool names grouped by the native write they require. */
	public const TOOLS = [
		'deck.board-update' => ['deck_edit_board', 'deck_set_board_archived'],
		'deck.stack-update' => ['deck_edit_stack'],
		'deck.stack-reorder' => ['deck_reorder_stacks'],
	];

	/** @param string $key Board management capability. @param callable(string,string):bool $probe Native method probe.
	 * @return bool Whether the required read and write methods exist. */
	public static function supports(string $key, callable $probe): bool {
		$operation = match ($key) {
			'deck.board-update' => [BoardService::class, 'update'],
			'deck.stack-update' => [StackService::class, 'update'],
			'deck.stack-reorder' => [StackService::class, 'reorder'],
		};
		$common = [[BoardMapper::class, 'findAllForUser'], [AclMapper::class, 'findAll'],
			[PermissionService::class, 'checkPermission'], [BoardService::class, 'setUserId']];
		$extra = $key === 'deck.board-update' ? [] : [[StackMapper::class, 'findAll']];
		foreach ([...$common, ...$extra, $operation] as [$class, $method]) {
			if (!$probe($class, $method)) {
				return false;
			}
		}
		return true;
	}
}
