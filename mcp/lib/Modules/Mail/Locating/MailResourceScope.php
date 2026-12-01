<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Locating;

use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use OCA\Mcp\Access\ResourceScope\ScopeReader;

/** The current operation's account allow-list. Native ownership remains the Integration boundary's responsibility. */
final class MailResourceScope {
	/** @param ScopeReader $reader scope of the current operation, never an independently cached policy */
	public function __construct(private ScopeReader $reader) {}

	/**
	 * @param string $uid authenticated actor
	 * @return void
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable before any native existence lookup if policy is unreadable
	 */
	public function assertReadable(string $uid): void {
		$this->reader->assertReadable($uid, 'mail');
	}

	/**
	 * @param string $uid authenticated actor
	 * @param int $accountId actual native account id; does not imply ownership or a grant
	 * @return bool true only when the operation's policy admits this account
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when policy cannot be read, never treated as unrestricted
	 */
	public function allowsAccount(string $uid, int $accountId): bool {
		$this->assertReadable($uid);
		return $this->reader->inScope($uid, 'mail', CompositeIdentity::account((string)$accountId));
	}
}
