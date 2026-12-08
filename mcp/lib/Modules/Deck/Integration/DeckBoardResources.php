<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use InvalidArgumentException;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Service\PermissionService;
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use Psr\Container\ContainerInterface;

/**
 * The boards an administrator may name in the Deck scope of a target user (SC-DK, contracts B.4/B.6), from Deck for
 * that user and never for the session: `BoardMapper::findAllForUser()` (own boards and boards shared to the user, a
 * group or a team; v1.18.5 line 171, v1.19.0 line 186) and `PermissionService::getPermissions()` with that user
 * (v1.18.5 line 71, v1.19.0 line 96). Board id and title only, never a card; deleted boards are not candidates. It
 * ignores MCP grants and scope, so the page shows what the account reaches in Deck. Native failures are thrown.
 */
final class DeckBoardResources implements DeckScopeResources {
	/** @param ContainerInterface $container Lazy native Deck services; Deck stays optional until the scope is used. */
	public function __construct(private ContainerInterface $container) {}

	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		return array_values(array_filter($ids, fn (string $id): bool => !$this->readable($uid, (int)$id)));
	}

	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		if ($parent !== null) {
			throw new InvalidArgumentException('Invalid request');
		}
		/** @var BoardMapper $boards */
		$boards = $this->container->get(BoardMapper::class);
		$items = [];
		foreach ($boards->findAllForUser($uid) as $board) {
			if ($board instanceof Board && $board->getDeletedAt() === 0) {
				$items[] = self::describe($board);
			}
		}
		return ['items' => $items, 'parent' => null];
	}

	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		$wanted = array_flip($ids);
		$named = [];
		foreach ($this->candidates($uid, $module, null)['items'] as $item) {
			if (isset($wanted[$item['id']]) && $this->readable($uid, (int)$item['id'])) {
				$named[$item['id']] = $item;
			}
		}
		return $named;
	}

	/**
	 * @param string $uid target user
	 * @param int $boardId native board id
	 * @return bool whether the target user may read the board in Deck
	 */
	private function readable(string $uid, int $boardId): bool {
		/** @var PermissionService $permissions */
		$permissions = $this->container->get(PermissionService::class);
		return ($permissions->getPermissions($boardId, $uid)[Acl::PERMISSION_READ] ?? false) === true;
	}

	/** @return array{id:string, name:string, path:null, excluded:false} */
	private static function describe(Board $board): array {
		return ['id' => (string)$board->getId(), 'name' => (string)$board->getTitle(), 'path' => null, 'excluded' => false];
	}
}
