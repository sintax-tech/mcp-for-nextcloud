<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Integration\{DeckMemberEffects, DeckServiceContext};

/** Verifies inherited ACLs under the administrator sharing rules and describes Deck's notification recipients. */
final class BoardCloneAudience {
	/** @param DeckMemberEffects $members Reusable Deck recipient and sharing policy.
	 * @param DeckServiceContext $services Account display names. */
	public function __construct(private DeckMemberEffects $members, private DeckServiceContext $services) {}

	/** @param string $actor New owner. @param list<array<string,mixed>> $entries Source ACLs.
	 * @param array<int,list<array<string,mixed>>> $lists Copied cards by list.
	 * @return array{access:list<array<string,mixed>>,board_notices:list<string>,assignment_notices:list<string>,people:list<array{id:string,display_name:string}>} Complete verified audience. */
	public function read(string $actor, array $entries, array $lists): array {
		$access = $eligible = $boardNotices = $assignmentNotices = [];
		$eligible['user'][$actor] = true;
		foreach ($entries as $entry) {
			$this->requireLocal($entry);
			$uids = $this->members->audience($actor, $entry);
			$eligible[$entry['type']][$entry['participant_id']] = true;
			foreach ($uids as $uid) {
				$eligible['user'][$uid] = true;
				if ($entry['type'] !== 'team' && $uid !== $actor) {
					$boardNotices[] = $uid;
				}
			}
			$access[] = $entry + ['display_name' => $this->members->displayName($entry), 'accounts' => $uids];
		}
		foreach ($lists as $cards) {
			foreach ($cards as $card) {
				foreach ($card['assignments'] as $recipient) {
					$this->requireLocal($recipient);
					$type = $recipient['type'];
					$uid = $recipient['participant_id'];
					$this->requireAssignee($recipient, $card, isset($eligible[$type][$uid]));
					if ($type === 'user' && $uid !== $actor) {
						$assignmentNotices[] = $uid;
					}
				}
			}
		}
		foreach ($entries as $entry) {
			$this->members->requireEnabled($entry);
		}
		return ['access' => $access, 'board_notices' => array_values(array_unique($boardNotices)),
			'assignment_notices' => array_values(array_unique($assignmentNotices)),
			'people' => $this->people(array_map(strval(...), array_keys($eligible['user'])))];
	}

	/** @param array<string,mixed> $recipient Native assignee. @param array<string,mixed> $card Authorized source card.
	 * @param bool $eligible Whether the assignee will have access. @return void Refuse unusable assignments. */
	private function requireAssignee(array $recipient, array $card, bool $eligible): void {
		$disabled = $this->members->isDisabled($recipient);
		if ($disabled || !$eligible) {
			$name = PlanText::inline(VisibleText::markControls($this->members->displayName($recipient)));
			$title = PlanText::inline(VisibleText::markControls($card['title']));
			throw new ToolFailure($disabled
				? Translator::t('The account %1$s assigned to card %2$s is disabled. Set with_assignments: false to duplicate without assignments.', [$name, $title])
				: Translator::t('%1$s, assigned to card %2$s, would lack access to the copy. Set with_assignments: false to duplicate without assignments.', [$name, $title]));
		}
	}

	/** @param array<string,mixed> $recipient ACL or card assignment. @return void Refuse external/unknown recipients before any write. */
	private function requireLocal(array $recipient): void {
		if (!in_array($recipient['type'], ['user', 'group', 'team'], true)) {
			throw new ToolFailure(Translator::t('This Deck board has a recipient from another server or an unsupported recipient. It cannot be duplicated with that recipient.'));
		}
	}

	/** @param list<string> $uids Directory account IDs. @return list<array{id:string,display_name:string}> Exact IDs and current display names. */
	private function people(array $uids): array {
		$uids = array_values(array_unique($uids));
		sort($uids, SORT_STRING);
		return array_map(fn (string $uid): array => ['id' => $uid, 'display_name' => $this->services->displayName($uid)], $uids);
	}
}
