<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{AclMapper, AssignmentMapper, BoardMapper, CardMapper, LabelMapper, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService};

/** Native capabilities needed to inspect and verify the audited Deck board clone. */
final class BoardCloneApi {
	/** Dedicated capability; create/share are useful independently of this operation. */
	public const KEY = 'deck.board-clone';
	/** Exact tools hidden when the native capability is unavailable. */
	public const TOOL = 'deck_clone_board';

	/** Pure probe holder. */
	private function __construct() {}

	/** @param callable(string,string):bool $probe Method presence check. @return bool Whether the clone API is available. */
	public static function supports(callable $probe): bool {
		foreach ([BoardService::class => ['clone', 'setUserId'], PermissionService::class => ['canCreate', 'checkPermission', 'userCan'],
			BoardMapper::class => ['find', 'findAllByOwner'], AclMapper::class => ['findAll'],
			StackMapper::class => ['findAll'], LabelMapper::class => ['findAll', 'findAssignedLabelsForCard'],
			CardMapper::class => ['findAllForStacks', 'findAllArchivedForStacks'], AssignmentMapper::class => ['findAll']] as $class => $methods) {
			foreach ($methods as $method) {
				if (!$probe($class, $method)) {
					return false;
				}
			}
		}
		return true;
	}

	/** @return bool Whether the positional arguments still select the effects audited for this tool. */
	public static function signature(): bool {
		$method = new \ReflectionMethod(BoardService::class, 'clone');
		return array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters())
			=== ['id', 'userId', 'withCards', 'withAssignments', 'withLabels', 'withDueDate', 'moveCardsToLeftStack', 'restoreArchivedCards'];
	}
}
