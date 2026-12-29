<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Member;
use OCA\Forms\Service\CirclesService;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager;

/** Resolves exact native recipients and reuses the server's local audience restrictions. */
class ShareAudience {
	public function __construct(private ShareAudienceRules $rules, private IManager $shares,
		private IUserManager $users, private IGroupManager $groups) {}

	/** @return array{label:string, members:list<string>} Display label and the verified local audience when restricted. */
	public function direct(string $actor, string $type, string $id, callable $get): array {
		$this->requireAllowed($this->rules->serverDenial($actor, $type));
		$members = [];
		$label = match ($type) {
			'user' => $this->exactUser($id),
			'group' => $this->exactGroup($id),
			'team' => $this->exactTeam($get(CirclesService::class), $id),
		};
		if ($label === null || ($type === 'user' && $actor === $id)) {
			throw new ToolFailure(ShareMessages::recipient());
		}
		if ($type === 'team' && $this->shares->shareWithGroupMembersOnly()) {
			$members = $this->teamMembers($get(CirclesManager::class), $id);
		}
		$this->requireAllowed($this->rules->groupDenial($actor, $type, $id, $members));
		return ['label' => $label, 'members' => $members];
	}

	/** @return void Requires instance-wide sharing to be allowed by both the server and Forms. */
	public function instance(string $actor, object $config, array $access): void {
		if (!$access['permitAllUsers']) {
			return;
		}
		$this->requireAllowed($this->rules->serverDenial($actor, 'group'));
		if ($this->shares->shareWithGroupMembersOnly() || !$config->getAllowPermitAll()
			|| ($access['showToAllUsers'] && !$config->getAllowShowToAll())) {
			throw new ToolFailure(ShareMessages::instanceDenied());
		}
	}

	/** @return string|null Exact, enabled local account label. */
	private function exactUser(string $id): ?string {
		$user = $this->users->get($id);
		return $user !== null && $user->getUID() === $id && $user->isEnabled() ? $user->getDisplayName() : null;
	}

	/** @return string|null Exact native group label. */
	private function exactGroup(string $id): ?string {
		$group = $this->groups->get($id);
		return $group !== null && $group->getGID() === $id ? $group->getDisplayName() : null;
	}

	/** @return string|null Exact local Team visible to the actor. */
	private function exactTeam(CirclesService $circles, string $id): ?string {
		$team = $circles->getVisibleCircle($id);
		return $team !== null && $team->getSingleId() === $id && $team->isLocal() ? $team->getDisplayName() : null;
	}

	/** @return list<string> Complete eligible local membership of an already visible Team, or a refusal. */
	private function teamMembers(CirclesManager $manager, string $id): array {
		$manager->startSuperSession();
		try {
			$team = $manager->getCircle($id);
			if (!$team->isLocal()) {
				throw new ToolFailure(ShareMessages::recipient());
			}
			$uids = [];
			foreach ($team->getInheritedMembers(true) as $member) {
				if ($member->getLevel() < Member::LEVEL_MEMBER) {
					continue;
				}
				$uid = $member->getUserId();
				if (!$member->isLocal() || $member->getUserType() !== Member::TYPE_USER || $this->exactUser($uid) === null || count($uids) >= 1000) {
					throw new ToolFailure(ShareMessages::recipient());
				}
				$uids[] = $uid;
			}
			sort($uids, SORT_STRING);
			return array_values(array_unique($uids));
		} finally {
			$manager->stopSession();
		}
	}

	/** @return void Reports the administrator policy that refuses the proposed audience. */
	private function requireAllowed(?string $reason): void {
		if ($reason !== null) {
			throw new ToolFailure(ShareMessages::policy($reason));
		}
	}
}
