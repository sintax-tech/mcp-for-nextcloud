<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Sharing;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Deck\Integration\DeckMemberBoard;
use OCA\Mcp\Modules\Deck\Integration\DeckMemberEffects;
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberText;

/** Rebuilds the complete approved membership change before any write. */
final class MemberPlan {
	/** @param DeckMemberBoard $boards Scoped and permission-checked board snapshots.
	 * @param DeckMemberEffects $effects Native audience and assignment facts.
	 * @param PlanState $signatures Instance-bound plan signatures. */
	public function __construct(private DeckMemberBoard $boards, private DeckMemberEffects $effects,
		private PlanState $signatures) {}

	/** @param string $tool Tool identity.
	 * @param array<string,mixed> $arguments Typed change parameters.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Read-only signed plan. */
	public function preview(string $tool, array $arguments, string $actor): array {
		return DeckMemberText::plan($this->prepare($tool, $arguments, $actor));
	}

	/** @param string $tool Tool identity.
	 * @param array<string,mixed> $arguments Typed change parameters.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Exact change and the native facts it depends on. */
	public function prepare(string $tool, array $arguments, string $actor): array {
		$add = $tool === 'deck_add_member';
		$remove = $tool === 'deck_remove_member';
		$board = $this->boards->read($actor, $arguments['board_id'], $remove ? 'remove' : 'share');
		$member = $this->target($board, $arguments, $add);
		if ($remove && $member['type'] === 'user' && $member['participant_id'] === $actor) {
			DeckMemberBoard::refuse();
		}
		$requested = $remove ? null : [
			'edit' => $arguments['edit'], 'share' => $arguments['share'], 'manage' => $arguments['manage'],
		];
		$before = $member['permissions'];
		$expected = $requested;
		if (!$remove && !$board['delegation']['manage']) {
			foreach ($board['delegation'] as $permission => $allowed) {
				if (!$allowed) {
					$expected[$permission] = $before[$permission] ?? false;
				}
			}
		}
		$expands = $add || (!$remove && array_diff_assoc(array_filter($expected), $before) !== []);
		$audience = $expands ? $this->effects->audience($actor, $member) : [];
		if ($expands) {
			$this->effects->requireEnabled($member);
		}
		$accountRemoval = $remove && $member['type'] === 'user';
		$cards = $accountRemoval ? $this->effects->assignments($actor, $board['board_id'], $member['participant_id']) : [];
		$remaining = $accountRemoval ? $this->indirect($board, $member['participant_id']) : [];
		$losesAccess = $remove && $board['owner'] !== $actor
			&& $this->effects->includes($member, $actor)
			&& !$this->hasOtherAccess($board, $member['acl_id'], $actor);
		$member['display_name'] = $this->effects->displayName($member);
		$plan = [
			'action' => $tool,
			'board' => ['id' => $board['board_id'], 'title' => $board['title'], 'owner' => $board['owner'],
				'owner_name' => $board['owner_name'], 'shared' => $board['owner'] !== $actor],
			'member' => $member,
			'requested' => $requested, 'expected' => $expected, 'audience_count' => count($audience),
			'assignments_removed' => $cards, 'remaining_access' => $remaining,
			'sends_notification' => $add && ($member['type'] === 'group'
				|| ($member['type'] === 'user' && $member['participant_id'] !== $actor)),
			'loses_board_access' => $losesAccess,
			'requiresSharedConfirmation' => $expands || $board['owner'] !== $actor,
			'untrusted_content' => true,
		];
		$plan[PlanState::ARGUMENT] = $this->signatures->of($tool, $actor, [$plan, $board, $audience]);
		return $plan;
	}

	/** @param array<string,mixed> $board Current board and direct ACLs.
	 * @param array<string,mixed> $arguments Validated target.
	 * @param bool $add Whether adding a new ACL.
	 * @return array<string,mixed> Unique local ACL target. */
	private function target(array $board, array $arguments, bool $add): array {
		$member = $add ? ['acl_id' => null, 'type' => $arguments['type'],
			'participant_id' => $arguments['participant_id'], 'permissions' => null] : null;
		foreach ($board['members'] as $entry) {
			if ($add && $entry['type'] === $member['type'] && $entry['participant_id'] === $member['participant_id']) {
				DeckMemberBoard::refuse();
			}
			if (!$add && $entry['acl_id'] === $arguments['acl_id']) {
				$member = $entry;
			}
		}
		if ($member === null || !in_array($member['type'], ['user', 'group', 'team'], true)
			|| ($member['type'] === 'user' && $member['participant_id'] === $board['owner'])) {
			DeckMemberBoard::refuse();
		}
		return $member;
	}

	/** @param array<string,mixed> $board Board with its current ACLs.
	 * @param int $removed Exact ACL that would be removed.
	 * @param string $actor Caller account.
	 * @return bool Whether another ACL still lets the caller read the board. */
	private function hasOtherAccess(array $board, int $removed, string $actor): bool {
		foreach ($board['members'] as $entry) {
			if ($entry['acl_id'] !== $removed && $this->effects->includes($entry, $actor)) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,mixed> $board Current board snapshot.
	 * @param string $uid Account losing its direct entry.
	 * @return list<array{type:string,id:string}> Indirect ACLs that still grant access. */
	public function indirect(array $board, string $uid): array {
		$access = [];
		foreach ($board['members'] as $entry) {
			if (in_array($entry['type'], ['group', 'team'], true)
				&& $this->effects->includes($entry, $uid)) {
				$access[] = ['type' => $entry['type'], 'id' => $entry['participant_id']];
			}
		}
		return $access;
	}
}
