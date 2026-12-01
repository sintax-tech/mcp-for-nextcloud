<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\PolicyStateMapper;
use Throwable;

/** Request-local DAV scope snapshots, reused by actor only while the global policy revision remains unchanged. */
final class ProtectionScopeSnapshots {
	private ?string $revision = null;
	/** @var array<string,ScopeGuard|null> Complete immutable snapshots; null is a known unavailable read. */
	private array $snapshots = [];

	/**
	 * @param FilesScope $scope Snapshot source, separate from chain evaluation.
	 * @param PolicyStateMapper $state Authoritative revision, including group saves with no UID invalidation list.
	 */
	public function __construct(private FilesScope $scope, private PolicyStateMapper $state) {}

	/**
	 * @param string $uid Authenticated actor of the DAV listing.
	 * @return ScopeGuard|null Snapshot or unavailable result for this actor and revision.
	 * @throws PolicyUnavailable When the revision cannot be read or keeps changing during assembly.
	 */
	public function forUser(string $uid): ?ScopeGuard {
		$key = 'u' . $uid;
		for ($attempt = 0; $attempt < 2; ++$attempt) {
			$before = $this->state->state()['revision'];
			if ($before !== $this->revision) {
				$this->revision = $before;
				$this->snapshots = [];
			}
			if (array_key_exists($key, $this->snapshots)) {
				return $this->snapshots[$key];
			}
			try {
				$snapshot = $this->scope->snapshot($uid);
			} catch (Throwable) {
				$snapshot = null;
			}
			if ($before === $this->state->state()['revision']) {
				return $this->snapshots[$key] = $snapshot;
			}
		}
		throw new PolicyUnavailable('Policy changed while reading DAV protection');
	}
}
