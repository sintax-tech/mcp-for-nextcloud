<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\AssignmentMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Mcp\Modules\Deck\Recipients\RecipientExpansion;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUserManager;

/** Native membership mutations and their affected assignments. */
final class DeckMemberEffects {
	private DeckRecipientDirectory $recipients;

	/** @param DeckServiceContext $services Native request and actor.
	 * @param IUserManager $users Account lookup.
	 * @param IGroupManager $groups Group lookup.
	 * @param IAppManager $apps Optional Teams app. */
	public function __construct(private DeckServiceContext $services, IUserManager $users,
		IGroupManager $groups, IAppManager $apps) {
		$this->recipients = new DeckRecipientDirectory($services, $users, $groups, $apps);
	}

	/** @param array<string,mixed> $member One local ACL target.
	 * @return list<string> Sorted current local account IDs reached by that ACL. */
	public function audience(array $member): array {
		$budget = new RecipientExpansion(static fn (): int => hrtime(true));
		$id = $member['participant_id'];
		$users = match ($member['type']) {
			'user' => [$this->recipients->user($id)],
			'group' => $this->recipients->group($id, $budget),
			'team' => $this->recipients->circle($id, $budget),
			default => DeckMemberBoard::refuse(),
		};
		foreach ($users as $user) {
			$budget->add($user);
		}
		return array_column($budget->members(), 'uid');
	}

	/** @param string $actor Caller UID.
	 * @param int $board Board ID.
	 * @param string $uid Direct account being removed.
	 * @return list<array{id:int,title:string}> All assignments the native delete would remove. */
	public function assignments(string $actor, int $board, string $uid): array {
		$this->services->assertUser($actor);
		$protection = CardProtectionRead::snapshot($this->services, null);
		/** @var AssignmentMapper $assignments */
		$assignments = $this->services->get(AssignmentMapper::class);
		/** @var CardMapper $cards */
		$cards = $this->services->get(CardMapper::class);
		$result = [];
		foreach ($assignments->findByParticipant($uid, Assignment::TYPE_USER) as $assignment) {
			$id = (int)$assignment->getCardId();
			$parent = $cards->findBoardId($id);
			if ($parent === null || ($parent === $board && !CardProtectionRead::allows($actor, $id, $protection))) {
				DeckMemberBoard::refuse();
			}
			if ($parent === $board) {
				$result[$id] = ['id' => $id, 'title' => $cards->find($id, false)->getTitle()];
			}
		}
		ksort($result, SORT_NUMERIC);
		return array_values($result);
	}

	/** @param string $actor Caller UID.
	 * @param array<string,mixed> $plan Approved mutation.
	 * @return int Native ACL identity. */
	public function write(string $actor, array $plan): int {
		$service = $this->services->bindUser($actor);
		$after = $plan['requested'];
		$member = $plan['member'];
		if ($after === null) {
			$service->deleteAcl($member['acl_id']);
			return $member['acl_id'];
		}
		$acl = $member['acl_id'] === null
			? $service->addAcl($plan['board_id'], DeckMemberBoard::types()[$member['type']], $member['participant_id'],
				$after['edit'], $after['share'], $after['manage'])
			: $service->updateAcl($member['acl_id'], $after['edit'], $after['share'], $after['manage']);
		return (int)$acl->getId();
	}
}
