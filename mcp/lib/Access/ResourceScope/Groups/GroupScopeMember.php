<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{MembershipReader, PolicyUnavailable};
use OCA\Mcp\Db\IdentityKey;
use OCP\IUserManager;
use Throwable;

/** Admits a separately chosen group member as picker context; it never makes a GID a resource owner. */
final class GroupScopeMember {
	/**
	 * @param IUserManager $users Resolves the explicitly selected user, never a guessed group owner.
	 * @param MembershipReader $membership Fresh native membership for each read or confirmation.
	 * @param GroupScopeSource $source Database/LDAP admission for restrictions, independent of grant trust.
	 */
	public function __construct(private IUserManager $users, private MembershipReader $membership, private GroupScopeSource $source) {}

	/**
	 * Runs before the existing per-user collection source; no resource lookup happens for a refused context.
	 * The member is navigation metadata only, never part of the stored group rule or its identity.
	 * @param string $gid Exact GID of the group being edited.
	 * @param string $memberUid Explicitly chosen existing member of that group.
	 * @return void
	 * @throws InvalidArgumentException For an invalid group, user or non-member, without private directory details.
	 * @throws PolicyUnavailable When the source or membership cannot be read reliably.
	 */
	public function require(string $gid, string $memberUid): void {
		IdentityKey::group($gid);
		IdentityKey::user($memberUid);
		$this->source->assertWritable($gid);
		try {
			$user = $this->users->get($memberUid);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Cannot read group navigation context', previous: $e);
		}
		if ($user === null || !in_array($gid, $this->membership->read($user, true), true)) {
			throw new InvalidArgumentException('Invalid group navigation context');
		}
	}
}
