<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IShare;

/** Resolves only accounts exposed to the actor by Nextcloud's native sharing search. */
final class InvitableGuestAccounts {
	/** @var array<string,IUser|null> Visible lookup results for this request only. */
	private array $resolved = [];
	/** @param ISearch $search Session-aware account enumeration and sharing restrictions. @param IUserManager $users Details of visible results only. */
	public function __construct(private ISearch $search, private IUserManager $users) {}

	/** @param string $input Email without mailto. @return IUser|null Invitable visible account, or no visible match. */
	public function find(string $input): ?IUser {
		$key = strtolower($input);
		if (array_key_exists($key, $this->resolved)) { return $this->resolved[$key]; }
		[$result] = $this->search->search($input, [IShare::TYPE_USER], false, 51, 0);
		$candidates = array_merge((array)($result['exact']['users'] ?? []), (array)($result['users'] ?? []));
		$accounts = [];
		foreach ($candidates as $candidate) {
			$uid = $candidate['value']['shareWith'] ?? null;
			if (!is_string($uid) || isset($accounts[$uid])) {
				continue;
			}
			$user = $this->users->get($uid);
			if ($user === null || !$user->isEnabled() || !is_string($user->getEMailAddress()) || $user->getEMailAddress() === '') {
				continue;
			}
			if (strcasecmp($user->getEMailAddress(), $input) === 0) {
				$accounts[$uid] = $user;
			}
		}
		if (count($accounts) > 1) {
			throw new CalendarArgumentException(CalendarMessages::attendeeNotFound($input));
		}
		return $this->resolved[$key] = ($accounts === [] ? null : reset($accounts));
	}
}
