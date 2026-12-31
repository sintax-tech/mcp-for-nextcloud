<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{AclMapper, AssignmentMapper, BoardMapper, CardMapper, StackMapper};
use OCA\Deck\Service\{BoardService, CirclesService, PermissionService};

/** Native methods consumed by board membership operations. */
final class DeckMemberApi {
	/** @param string $key Read or mutation capability.
	 * @param callable(string,string):bool $probe Lazy native method inspection.
	 * @return bool Whether each consumed method exists. */
	public static function supports(string $key, callable $probe): bool {
		$methods = $key === 'deck.members' ? [
			BoardService::class => ['setUserId'], BoardMapper::class => ['find'],
			AclMapper::class => ['findAll'], PermissionService::class => ['checkPermission', 'userCan', 'findUsers'],
			CirclesService::class => ['getCircle'],
		] : [
			BoardService::class => ['addAcl', 'updateAcl', 'deleteAcl'],
			AssignmentMapper::class => ['findByParticipant'], CardMapper::class => ['find'], StackMapper::class => ['find'],
			CirclesService::class => ['isUserInCircle'],
		];
		foreach ($methods as $class => $members) {
			foreach ($members as $method) {
				if (!$probe($class, $method)) {
					return false;
				}
			}
		}
		return true;
	}
}
