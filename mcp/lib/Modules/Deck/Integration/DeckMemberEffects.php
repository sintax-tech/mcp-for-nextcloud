<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\AclMapper;
use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\AssignmentMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\Service\CirclesService;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Recipients\RecipientResolutionException;
use OCA\Mcp\Platform\FileAccess\ShareAudienceRules;
use OCP\AppFramework\Db\DoesNotExistException;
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
	 * @param IAppManager $apps Optional Teams app.
	 * @param ShareAudienceRules $rules Administrator sharing constraints. */
	public function __construct(private DeckServiceContext $services, private IUserManager $users,
		private IGroupManager $groups, IAppManager $apps, private ShareAudienceRules $rules) {
		$this->recipients = new DeckRecipientDirectory($services, $users, $groups, $apps);
	}

	/** @param string $actor Caller UID.
	 * @param array<string,mixed> $member One local ACL target.
	 * @return list<string> Sorted current local account IDs reached by that ACL. */
	public function audience(string $actor, array $member): array {
		$type = $member['type'];
		$id = $member['participant_id'];
		$this->requirePolicy($this->rules->serverDenial($actor, $type));
		$budget = new RecipientExpansion(static fn (): int => hrtime(true));
		try {
			$users = match ($type) {
				'user' => [$this->recipients->user($id)],
				'group' => $this->recipients->group($id, $budget),
				'team' => $this->recipients->circle($id, $budget),
				default => DeckMemberBoard::refuse(),
			};
			foreach ($users as $user) {
				$budget->add($user);
			}
		} catch (RecipientResolutionException $error) {
			throw new ToolFailure(match ($error->reason) {
				'limit' => Translator::t('This Deck board recipient has too many members to verify.'),
				'unsupported' => Translator::t('This Deck board recipient includes unsupported accounts.'),
				default => Translator::t('The Deck board recipient could not be resolved.'),
			});
		}
		$audience = array_column($budget->members(), 'uid');
		$this->requirePolicy($this->rules->groupDenial($actor, $type, $id, $audience));
		return $audience;
	}

	/** @param string|null $reason Reusable sharing policy result.
	 * @return void Report the administrator rule that stopped the change. */
	private function requirePolicy(?string $reason): void {
		if ($reason !== null) {
			throw new ToolFailure(match ($reason) {
				'disabled' => Translator::t('Sharing is turned off on this server.'),
				'account' => Translator::t('Your administrator turned sharing off for your account.'),
				'groups' => Translator::t('Sharing with groups is turned off on this server.'),
				'own_groups' => Translator::t('On this server you can only share with groups you are a member of.'),
				default => Translator::t('On this server you can only share with people who are in one of your groups.'),
			});
		}
	}

	/** @param array<string,mixed> $member A local ACL.
	 * @return void Refuse granting or updating access for a disabled account. */
	public function requireEnabled(array $member): void {
		if ($this->isDisabled($member)) {
			throw new ToolFailure(Translator::t('This Deck board recipient account is disabled.'));
		}
	}

	/** @param array<string,mixed> $member Local ACL or assignee. @return bool Whether the direct account is disabled. */
	public function isDisabled(array $member): bool {
		return $member['type'] === 'user' && $this->users->get($member['participant_id'])?->isEnabled() === false;
	}

	/** @param array<string,mixed> $member Visible ACL or proposed local recipient.
	 * @return string Native display name or exact ID when no name exists. */
	public function displayName(array $member): string {
		$id = $member['participant_id'];
		return match ($member['type']) {
			'user' => $this->users->get($id)?->getDisplayName() ?: $id,
			'group' => $this->groups->get($id)?->getDisplayName() ?: $id,
			'team' => $this->services->get(CirclesService::class)->getCircle($id)?->getDisplayName() ?: $id,
			default => $id,
		};
	}

	/** @param array<string,mixed> $member Visible ACL entry.
	 * @param string $uid Exact account to check.
	 * @return bool Whether the ACL grants this account read access. */
	public function includes(array $member, string $uid): bool {
		$id = $member['participant_id'];
		return match ($member['type']) {
			'user' => $id === $uid,
			'group' => $this->groups->isInGroup($uid, $id),
			'team' => $this->services->get(CirclesService::class)->isUserInCircle($id, $uid),
			default => false,
		};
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
		/** @var StackMapper $stacks */
		$stacks = $this->services->get(StackMapper::class);
		$result = [];
		foreach ($assignments->findByParticipant($uid, Assignment::TYPE_USER) as $assignment) {
			$id = (int)$assignment->getCardId();
			try {
				$card = $cards->find($id, false);
				$stack = $stacks->find($card->getStackId());
			} catch (DoesNotExistException) {
				// Native removal joins assignments to existing cards and stacks.
				continue;
			}
			if ((int)$stack->getBoardId() !== $board) {
				continue;
			}
			if (!CardProtectionRead::allows($actor, $id, $protection)) {
				DeckMemberBoard::refuse();
			}
			$result[$id] = ['id' => $id, 'title' => $card->getTitle()];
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
			$deleted = $service->deleteAcl($member['acl_id']);
			if ($deleted === null || (int)$deleted->getId() !== $member['acl_id']) {
				DeckMemberBoard::refuse();
			}
			return $member['acl_id'];
		}
		$acl = $member['acl_id'] === null
			? $service->addAcl($plan['board']['id'], DeckMemberBoard::types()[$member['type']], $member['participant_id'],
				$after['edit'], $after['share'], $after['manage'])
			: $service->updateAcl($member['acl_id'], $after['edit'], $after['share'], $after['manage']);
		return (int)$acl->getId();
	}

	/** @param string $actor Caller after removing their last access path.
	 * @param int $board Previously authorized board.
	 * @param int $id Exact removed ACL ID.
	 * @return void Verify only absence of that ACL, without returning other board data. */
	public function requireRemoved(string $actor, int $board, int $id): void {
		$this->services->assertUser($actor);
		foreach ($this->services->get(AclMapper::class)->findAll($board) as $acl) {
			if ((int)$acl->getId() === $id) {
				DeckMemberBoard::refuse();
			}
		}
	}
}
