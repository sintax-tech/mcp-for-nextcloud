<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\DeckExecutionContext;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;
use OCP\IUserManager;

/**
 * The read-only plan of deck_clone_card: the original and what Deck will copy, both places, the labels Deck will create
 * on another board, the owner the copy keeps and the two writes without rollback. Nothing is written.
 */
final class CloneCardPreview {
	/**
	 * @param DeckExecutionContext $context lazy per-caller collaborators
	 * @param GrantPolicy $grants permissions of this app the copy needs
	 * @param IUserManager|null $users display names of the owner and the assignees; uids are shown without it
	 */
	public function __construct(private DeckExecutionContext $context, private GrantPolicy $grants, private ?IUserManager $users = null) {
	}

	/**
	 * @param array<string,mixed> $arguments cardId and the optional stackId
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the plan
	 */
	public function plan(array $arguments, string $userId): array {
		return $this->context->preview(CloneCardHandler::TOOL, fn (): array => $this->prepare($arguments, $userId), $userId);
	}

	/**
	 * @param array<string,mixed> $arguments cardId and the optional stackId
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the plan body
	 */
	private function prepare(array $arguments, string $userId): array {
		$gateway = $this->context->gateway();
		$source = CloneSource::read($gateway, $userId, (int)$arguments['cardId']);
		$source->requireGrants(fn (string $operation): bool => $this->grants->granted($userId, 'deck', $operation));
		$stackId = isset($arguments['stackId']) ? (int)$arguments['stackId'] : $source->stackId;
		$origin = $this->origin($userId, $source);
		$destination = $this->context->place($userId, $stackId);
		// Only labels make the destination board matter: Deck reuses or creates them there, and needs manage to do it.
		$target = $source->labels === [] ? null : $gateway->boardLabels()->stackLabels($userId, $stackId);
		$crossBoard = $target === null ? null : (int)$target['boardId'] !== $source->boardId;
		$existing = $target === null ? [] : array_column($target['labels'], 'title');
		return [
			'action' => CloneCardHandler::TOOL,
			'card' => ['id' => $source->id, 'title' => VisibleText::markControls($source->title), 'color' => $source->color, 'owner' => $source->owner,
				'ownerDisplayName' => $this->name($source->owner), 'labels' => array_map(VisibleText::markControls(...), $source->labelTitles()),
				'assignees' => array_map(fn (string $uid): string => $this->name($uid), $source->assignees)],
			'origin' => $origin,
			'destination' => $destination,
			'sameList' => $source->stackId === $stackId,
			'crossBoard' => $crossBoard,
			'labelsCreated' => $crossBoard === true && $target['manage'] ? array_values(array_map(VisibleText::markControls(...), array_diff($source->labelTitles(), $existing))) : [],
			'labelsNeedManage' => $crossBoard === true && !$target['manage'],
			'foreignOwner' => $source->owner !== $userId,
			'colorStep' => $source->color !== null,
			// Only the destination is written; a shared origin is only read and asks no confirmation.
			'shared' => $destination['shared'] ? [$destination] : [],
			'recoverable' => false,
			'message' => $source->color === null ? DeckCloneMessages::planWithoutColor() : DeckCloneMessages::plan(),
		] + ($source->color === null ? [] : ['warning' => DeckCloneMessages::noRollback()]);
	}

	/**
	 * Where the original is, from reads only: Deck's clone needs read on the original, never edit, so a template board
	 * shared read-only can be the source. Its board and list come from the boards and lists the caller can read.
	 *
	 * @param string $userId authenticated caller
	 * @param CloneSource $source the original, already read
	 * @return array{stackId:int,list:string|null,board:string,owner:string,ownerDisplayName:string,shared:bool} the place
	 */
	private function origin(string $userId, CloneSource $source): array {
		$gateway = $this->context->gateway();
		$board = null;
		foreach ($gateway->listBoards($userId) as $candidate) {
			if ((int)$candidate->getId() === $source->boardId) {
				$board = $candidate;
				break;
			}
		}
		$owner = (string)($board?->getOwner() ?? '');
		return ['stackId' => $source->stackId,
			'list' => (new \OCA\Mcp\Modules\Deck\Integration\DeckPlanProjection($gateway))->listTitle($userId, $source->stackId),
			'board' => VisibleText::markControls((string)($board?->getTitle() ?? '')), 'owner' => $owner, 'ownerDisplayName' => $owner === '' ? '' : $this->name($owner),
			'shared' => $owner !== $userId];
	}

	/**
	 * @param string $uid account
	 * @return string its display name, or the uid when it cannot be resolved
	 */
	private function name(string $uid): string {
		$name = $this->users?->get($uid)?->getDisplayName();
		return is_string($name) && $name !== '' ? VisibleText::markControls($name) : VisibleText::markControls($uid);
	}
}
