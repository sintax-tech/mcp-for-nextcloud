<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Integration\{DeckMemberEffects, DeckServiceContext};

/** Verifies inherited ACLs under the administrator sharing rules and describes Deck's notification recipients. */
final class BoardCloneAudience {
	/** @param DeckMemberEffects $members Reusable Deck recipient and sharing policy.
	 * @param DeckServiceContext $services Account display names. */
	public function __construct(private DeckMemberEffects $members, private DeckServiceContext $services) {}

	/** @param string $actor New owner. @param list<array<string,mixed>> $entries Source ACLs.
	 * @param array<int,list<array<string,mixed>>> $lists Copied cards by list.
	 * @return array{access:list<array<string,mixed>>,board_notices:list<array{id:string,display_name:string}>,assignment_notices:list<array{id:string,display_name:string}>} Complete verified audience. */
	public function read(string $actor, array $entries, array $lists): array {
		$access = $eligible = $boardNotices = $assignmentNotices = [];
		$eligible['user'][$actor] = true;
		foreach ($entries as $entry) {
			$this->requireLocal($entry);
			$this->members->requireEnabled($entry);
			$uids = $this->members->audience($actor, $entry);
			$eligible[$entry['type']][$entry['participant_id']] = true;
			foreach ($uids as $uid) {
				$eligible['user'][$uid] = true;
				if ($entry['type'] !== 'team' && $uid !== $actor) {
					$boardNotices[] = $uid;
				}
			}
			$access[] = $entry + ['display_name' => $this->members->displayName($entry), 'accounts' => $this->people($uids)];
		}
		foreach ($lists as $cards) {
			foreach ($cards as $card) {
				foreach ($card['assignments'] as $recipient) {
					$this->requireLocal($recipient);
					$type = $recipient['type'];
					$uid = $recipient['participant_id'];
					if (!isset($eligible[$type][$uid])) {
						throw new ToolFailure(Translator::t('A copied card is assigned to a recipient who would lack access to the new Deck board.'));
					}
					$this->members->requireEnabled($recipient);
					if ($type === 'user' && $uid !== $actor) {
						$assignmentNotices[] = $uid;
					}
				}
			}
		}
		return ['access' => $access, 'board_notices' => $this->people($boardNotices),
			'assignment_notices' => $this->people($assignmentNotices)];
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
