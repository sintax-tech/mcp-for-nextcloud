<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager;

/** The core sharing policy for a local audience, reusable by app-specific sharing services. */
final class ShareAudienceRules {
	/** @param IManager $shares Server sharing policy.
	 * @param IUserManager $users Local account directory.
	 * @param IGroupManager $groups Native group directory. */
	public function __construct(private IManager $shares, private IUserManager $users, private IGroupManager $groups) {}

	/** @param string $actor Caller UID.
	 * @param string $type User, group or team.
	 * @return string|null Refusal reason before resolving the named recipient. */
	public function serverDenial(string $actor, string $type): ?string {
		return match (true) {
			!$this->shares->shareApiEnabled() => 'disabled',
			$this->shares->sharingDisabledForUser($actor) => 'account',
			$type !== 'user' && !$this->shares->allowGroupSharing() => 'groups',
			default => null,
		};
	}

	/** @param string $actor Caller UID.
	 * @return string|null Refusal reason for creating a public link under the core configuration. */
	public function linkDenial(string $actor): ?string {
		return $this->serverDenial($actor, 'user')
			?? ($this->shares->shareApiAllowLinks($this->users->get($actor)) ? null : 'links');
	}

	/** @param string $actor Caller UID.
	 * @param string $type User, group or team.
	 * @param string $id Exact recipient ID.
	 * @param list<string> $teamMembers Complete local audience for a team.
	 * @return string|null Refusal reason under the administrator's group restrictions. */
	public function groupDenial(string $actor, string $type, string $id, array $teamMembers = []): ?string {
		if (!$this->shares->shareWithGroupMembersOnly()) {
			return null;
		}
		$sharer = $this->users->get($actor);
		$excluded = $this->shares->shareWithGroupMembersOnlyExcludeGroupsList();
		if ($type === 'group') {
			$group = $this->groups->get($id);
			return $sharer !== null && $group !== null && !in_array($id, $excluded, true) && $group->inGroup($sharer)
				? null : 'own_groups';
		}
		$common = $sharer === null ? [] : array_diff($this->groups->getUserGroupIds($sharer), $excluded);
		foreach ($type === 'team' ? $teamMembers : [$id] as $uid) {
			$other = $this->users->get($uid);
			if ($other === null || array_intersect($common, $this->groups->getUserGroupIds($other)) === []) {
				return 'group_members';
			}
		}
		return $type === 'team' && $teamMembers === [] ? 'group_members' : null;
	}
}
