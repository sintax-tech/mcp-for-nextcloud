<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;

/** The tool-facing account boundary: native ownership narrowed by the current operation's account scope. */
final class ScopedMailGateway extends MailGateway {
	/**
	 * @param MailGateway $native raw owned-account reader, kept inside this decorator
	 * @param MailResourceScope $scope policy snapshot of the current operation
	 */
	public function __construct(private MailGateway $native, private MailResourceScope $scope) {}

	/** {@inheritDoc} */
	public function accounts(string $userId): array {
		$this->scope->assertReadable($userId);
		return array_values(array_filter($this->native->accounts($userId),
			fn (array $row): bool => $this->ownedAccount($userId, $row['id']) !== null));
	}

	/** {@inheritDoc} */
	public function ownedAccount(string $userId, int $accountId): ?object {
		$this->scope->assertReadable($userId);
		$account = $this->native->ownedAccount($userId, $accountId);
		if ($account === null || $this->scope->allowsAccount($userId, $accountId)) { return $account; }
		// The account is context only: every folder consumer still asks allowsMailbox independently.
		foreach ($this->native->mailboxes($userId, $account) as $row) {
			if ($this->scope->allowsMailbox($userId, $accountId, $row['id'])) { return $account; }
		}
		return null;
	}

	/** {@inheritDoc} */
	public function mailboxes(string $userId, object $account): array {
		$this->scope->assertReadable($userId);
		if ((string)$account->getUserId() !== $userId) {
			return [];
		}
		$owned = $this->native->ownedAccount($userId, (int)$account->getId());
		return $owned === null ? [] : array_values(array_filter($this->native->mailboxes($userId, $owned),
			fn (array $row): bool => $this->scope->allowsMailbox($userId, (int)$owned->getId(), $row['id'])));
	}

	/**
	 * Pure projection of an account already returned by ownedAccount(); performs no resource lookup.
	 *
	 * @param object $account native account already authorized by the caller's lookup
	 * @return array{id:int, name:string, email:string} the existing public account shape
	 */
	public function accountRow(object $account): array {
		return $this->native->accountRow($account);
	}
}
