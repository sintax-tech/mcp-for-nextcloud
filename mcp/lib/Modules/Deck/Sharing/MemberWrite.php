<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Sharing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Modules\Deck\Integration\DeckMemberBoard;
use OCA\Mcp\Modules\Deck\Integration\DeckMemberEffects;
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberText;
use Psr\Log\LoggerInterface;
use Throwable;

/** Applies a signed change once and checks the resulting ACL and assignments. */
final class MemberWrite {
	/** @param MemberPlan $plans Read-only preparation and admission.
	 * @param DeckMemberBoard $boards Native ACL read-back.
	 * @param DeckMemberEffects $effects Native mutation and assignment read-back.
	 * @param LoggerInterface $logger Operational errors without private board content. */
	public function __construct(private MemberPlan $plans, private DeckMemberBoard $boards,
		private DeckMemberEffects $effects, private LoggerInterface $logger) {}

	/** @param string $tool Exact tool identity.
	 * @param array<string,mixed> $arguments Validated write and approval flags.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Plan or verified outcome. */
	public function execute(string $tool, array $arguments, string $actor): array {
		$plan = $this->plans->prepare($tool, $arguments, $actor);
		if (!WriteGate::confirmed($arguments)) {
			return WriteGate::envelope(['name' => $tool], DeckMemberText::plan($plan));
		}
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['requiresSharedConfirmation'] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged(DeckMemberText::plan($plan));
		}
		try {
			$id = $this->effects->write($actor, $plan);
			return DeckMemberText::result($this->verify($actor, $id, $plan));
		} catch (Throwable $error) {
			$this->logger->warning('MCP Deck member change not confirmed: {exception}', ['exception' => $error::class]);
			return DeckMemberText::result(['confirmed' => false, 'message' => Translator::t('Deck did not confirm the membership change. Check the board before trying again.')]);
		}
	}

	/** @param string $actor Caller UID.
	 * @param int $id ACL identity after the native call.
	 * @param array<string,mixed> $plan Approved mutation.
	 * @return array<string,mixed> Observed ACL and assignment result. */
	private function verify(string $actor, int $id, array $plan): array {
		if ($plan['loses_board_access']) {
			$this->effects->requireRemoved($actor, $plan['board']['id'], $id);
			return ['confirmed' => true, 'board_id' => $plan['board']['id'], 'removed_acl_id' => $id,
				'assignments_removed' => [], 'remaining_access' => [], 'lost_board_access' => true];
		}
		$board = $this->boards->read($actor, $plan['board']['id']);
		$member = array_column($board['members'], null, 'acl_id')[$id] ?? null;
		$target = $plan['member'];
		if ($plan['requested'] !== null) {
			if ($member === null || $target['type'] !== $member['type'] || $target['participant_id'] !== $member['participant_id']
				|| ($target['acl_id'] !== null && $target['acl_id'] !== $id)) {
				DeckMemberBoard::refuse();
			}
			return ['confirmed' => true, 'board_id' => $plan['board']['id'], 'member' => DeckMemberText::member($member + ['display_name' => $this->effects->displayName($member)]),
				'permissions_adjusted' => $member['permissions'] !== $plan['requested']]
				+ ($target['permissions'] === $member['permissions'] ? ['changed' => false] : []);
		}
		if ($member !== null) {
			DeckMemberBoard::refuse();
		}
		$remaining = [];
		if ($target['type'] === 'user') {
			if ($this->effects->assignments($actor, $plan['board']['id'], $target['participant_id']) !== []) {
				DeckMemberBoard::refuse();
			}
			$remaining = $this->plans->indirect($board, $target['participant_id']);
		}
		return ['confirmed' => true, 'board_id' => $plan['board']['id'], 'removed_acl_id' => $id,
			'assignments_removed' => DeckMemberText::cards($plan['assignments_removed']), 'remaining_access' => $remaining];
	}
}
