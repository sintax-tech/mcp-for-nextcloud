<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy\Transactions;

use OCA\Mcp\Access\Policy\PolicyOutbox;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\Config\IUserConfig;

/** One writer's admission and active-attempt state, shared explicitly with its transaction. */
final class PolicyContext {
	/** @var bool False after rollback, uncertain commit or cache failure abandons this writer. */
	public bool $usable = true;
	/** @var PolicyAttempt|null The active local phase, cleared on success and failure. */
	public ?PolicyAttempt $attempt = null;

	/**
	 * Rejects every subsequent admission after abandonment.
	 *
	 * @throws PolicyUnavailable When unusable.
	 */
	public function assertUsable(): void {
		if (!$this->usable) {
			throw new PolicyUnavailable('Policy context was abandoned');
		}
	}

	/**
	 * Refreshes a cache discovered under the mutex and registers it for settlement after commit or rollback.
	 * @param IUserConfig $userConfig official cache service
	 * @param string $uid exact cache owner
	 * @throws \LogicException Outside a policy attempt.
	 * @throws PolicyUnavailable If invalidating the cache fails.
	 */
	public function touchUserConfig(IUserConfig $userConfig, string $uid): void {
		$attempt = $this->attempt ?? throw new \LogicException('User config requires a policy attempt');
		$attempt->userConfigOwners[] = $uid;
		try {
			$userConfig->clearCache($uid, false);
		} catch (\Throwable $e) {
			$this->usable = false;
			throw new PolicyUnavailable('Cannot clear policy caches; context abandoned', previous: $e);
		}
	}

	/** @throws \LogicException Outside an active command of the shared writer. */
	public function assertLocalAttempt(): void {
		if ($this->attempt === null) {
			throw new \LogicException('An active local policy attempt is required');
		}
	}

	/**
	 * Returns the same local-phase snapshot exposed by the historical writer.
	 * @return array{outbox:PolicyOutbox, state:array{revision:string, lock_seq:string, auth_epoch:string}, cut:bool}
	 * @throws \LogicException Outside a local command attempt.
	 */
	public function localPhase(): array {
		if ($this->attempt === null) {
			throw new \LogicException('Revocations run only in the local phase of a policy command');
		}
		return ['outbox' => $this->attempt->outbox, 'state' => $this->attempt->state, 'cut' => $this->attempt->cut];
	}
}
