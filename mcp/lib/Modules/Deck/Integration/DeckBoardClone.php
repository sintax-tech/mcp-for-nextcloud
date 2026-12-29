<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Board, BoardMapper};
use OCA\Deck\Service\PermissionService;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\L10N\IFactory;

/** Calls the native clone and locates the resulting board, including possible partial copies. */
final class DeckBoardClone {
	/** @param DeckServiceContext $services Native services bound to the caller.
	 * @param IFactory $languages Native Deck translations used for the copy suffix. */
	public function __construct(private DeckServiceContext $services, private IFactory $languages) {}

	/** @param string $actor Authenticated caller. @return void Require native permission to create before reading a source. */
	public function requireCreation(string $actor): void {
		$this->services->bindUser($actor);
		if (!$this->services->get(PermissionService::class)->canCreate()) {
			throw new ToolFailure(Translator::t('Deck does not allow your account to create boards.'));
		}
	}

	/** @param string $actor Authenticated caller. @param int $id Authorized source board.
	 * @return array{color:string,title:string} Native values determining the identity of the new board. */
	public function identity(string $actor, int $id): array {
		$this->services->assertUser($actor);
		$board = $this->services->get(BoardMapper::class)->find($id);
		if ($board->getExternalId() !== null) {
			throw new ToolFailure(Translator::t('A Deck board from another server cannot be duplicated.'));
		}
		return ['color' => $board->getColor(),
			'title' => $board->getTitle() . ' (' . $this->languages->get('deck')->t('copy') . ')'];
	}

	/** @param string $actor Authenticated caller. @return array<int,Board> Fresh owned boards indexed by exact ID. */
	public function owned(string $actor): array {
		$this->services->assertUser($actor);
		$result = [];
		foreach ($this->services->get(BoardMapper::class)->findAllByOwner($actor) as $board) {
			$result[(int)$board->getId()] = $board;
		}
		return $result;
	}

	/** @param string $actor Owner of a possible new copy. @param array<int,Board> $before Owned boards before the call.
	 * @param array{color:string,title:string} $identity Expected board identity.
	 * @return int|null Single matching new board ID, a candidate only. */
	public function candidate(string $actor, array $before, array $identity): ?int {
		$matches = array_filter(array_diff_key($this->owned($actor), $before), static fn (Board $board): bool =>
			$board->getTitle() === $identity['title'] && $board->getColor() === $identity['color']
			&& (int)$board->getDeletedAt() === 0);
		return count($matches) === 1 ? array_key_first($matches) : null;
	}

	/** @param string $actor Authenticated caller. @param int $id Source board. @param array<string,bool> $options Approved options.
	 * @return int Exact new ID if Deck completed, with no retry or rollback on failure. */
	public function duplicate(string $actor, int $id, array $options): int {
		$result = $this->services->bindUser($actor)->clone($id, $actor, $options['with_cards'], $options['with_assignments'],
			$options['with_labels'], $options['with_due_date'], false, false);
		return (int)$result->getId();
	}
}
