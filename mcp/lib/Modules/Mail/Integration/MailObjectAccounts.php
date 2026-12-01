<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Access\ResourceScope\MailObjectScope;
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use Throwable;

/** Account-wide quotas require an admitted whole account and native ownership; delegation never grants ownership. */
final class MailObjectAccounts implements MailObjectScope {
	/** @param MailResourceScope $scope current operation's account gate @param GrantPolicy $policy same operation's restriction mode @param MailGateway $accounts native owned-account boundary, without IMAP */
	public function __construct(private MailResourceScope $scope, private GrantPolicy $policy, private MailGateway $accounts) {}

	/** {@inheritDoc} */
	public function allows(string $userId, string $objectType, string $objectId): bool {
		$this->scope->assertReadable($userId);
		if ($this->policy->scopeItems($userId, 'mail') === null) {
			return true;
		}
		if ($objectType !== 'quota' || !(new DecimalIdentity())->accepts($objectId)
			|| !$this->scope->allowsAccount($userId, (int)$objectId)) {
			return false;
		}
		try {
			return $this->accounts->ownedAccount($userId, (int)$objectId) !== null;
		} catch (MailUnavailableException) {
			// Mail disabled or unsupported for this actor makes its stale quota absent, without blocking other apps.
			return false;
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable $error) {
			throw new PolicyUnavailable('The notification inbox is unavailable.', previous: $error);
		}
	}
}
