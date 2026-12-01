<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;
use Throwable;

/** Immutable actor-bound inbox item policy with native owner provenance, separate from collection policy. */
final readonly class EventNotificationContext {
	/** @param string $actor Fixed inbox actor. @param EventRuleSnapshot $policy Complete operation-owned item policy.
	 * @param list<string> $owners Native facts only. @param string $ownersState Explicit resolved or not_required, never indeterminate.
	 */
	private function __construct(public string $actor, private EventRuleSnapshot $policy, private array $owners, public string $ownersState) {}

	/** @param string $actor Fixed enabled inbox actor. @param EventRuleSnapshot $policy Complete item snapshot.
	 * @param EventNotificationSource $source Trusted native metadata source, never an array of authority from a caller.
	 * @return self Owner enumeration happens once only when a common administrative rule needs it.
	 * @throws PolicyUnavailable Actor, native owner or source indeterminate, without private exception chains.
	 */
	public static function fromSource(string $actor, EventRuleSnapshot $policy, EventNotificationSource $source): self {
		try {
			IdentityKey::user($actor);
			$required = $policy->notificationNeedsOwners();
			$owners = $required ? $source->possibleOwners($actor) : [];
			if (!array_is_list($owners)) { throw new PolicyUnavailable(); }
			foreach ($owners as $owner) { if (!is_string($owner)) { throw new PolicyUnavailable(); } IdentityKey::user($owner); }
			return new self($actor, $policy, array_values(array_unique($owners)), $required ? 'resolved' : 'not_required');
		} catch (Throwable) { throw new PolicyUnavailable('Calendar reminder policy unavailable'); }
	}

	/** @param string $actor Must equal the owning inbox actor. @param string $type Native object type, not formatter text.
	 * @param string $id Native sha256(UID) for DAV reminders; no raw UID lookup is performed.
	 * @return bool Same-UID/RID ambiguity suppresses the whole reminder; unresolved origins close only under applicable item policy.
	 * @throws PolicyUnavailable Context belongs to another actor or its complete policy is unavailable.
	 */
	public function allows(string $actor, string $type, string $id): bool {
		if ($actor !== $this->actor) { throw new PolicyUnavailable('Calendar reminder policy unavailable'); }
		if (!$this->policy->hasApplicableNotificationRules($actor, $this->owners)) { return true; }
		if ($type !== 'dav' || preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) { return false; }
		return !$this->policy->excludesNotificationHash($actor, $id, $this->owners);
	}
}
