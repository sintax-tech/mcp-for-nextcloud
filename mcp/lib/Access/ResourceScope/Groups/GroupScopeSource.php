<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;
use OCP\Group\Backend\INamedBackend;
use OCP\{GroupInterface, IGroupManager};

/** Fresh OCP source admission for restrictions, never the predicate that grants access. */
final class GroupScopeSource {
	/** @param IGroupManager $groups The native registry of group backends. */
	public function __construct(private IGroupManager $groups) {}

	/**
	 * @param string $gid Exact group identity.
	 * @param bool $allowMissing Explicit removal may clear a restriction after its directory group was deleted.
	 * @return void
	 * @throws \InvalidArgumentException For an invalid or absent group being newly restricted.
	 * @throws UnsupportedGroupSource For a known source that cannot restrict resources.
	 * @throws PolicyUnavailable For a failed or ambiguous directory source.
	 */
	public function assertWritable(string $gid, bool $allowMissing = false): void {
		$found = $this->inspect($gid);
		if ($found !== [] && !in_array($found[0], ['Database', 'LDAP'], true)) {
			throw new UnsupportedGroupSource('Unsupported group restriction source');
		}
		if ($found === [] && !$allowMissing) { throw new \InvalidArgumentException('Unknown group'); }
	}

	/**
	 * @param string $gid Exact native group identity.
	 * @return bool Fresh existence, including a known unsupported source; ambiguity never means absence.
	 */
	public function exists(string $gid): bool {
		return $this->inspect($gid) !== [];
	}

	/**
	 * @param string $gid Exact native group identity.
	 * @return list<string> Zero or one reliable source name.
	 * @throws PolicyUnavailable For unreadable or ambiguous directory state.
	 */
	private function inspect(string $gid): array {
		IdentityKey::group($gid);
		try {
			$backends = $this->groups->getBackends();
			if (!is_array($backends)) { throw new \UnexpectedValueException('Invalid backend registry'); }
			$found = [];
			foreach ($backends as $backend) {
				if (!$backend instanceof GroupInterface) { throw new \UnexpectedValueException('Invalid group backend'); }
				$exists = $backend->groupExists($gid);
				if (!is_bool($exists)) { throw new \UnexpectedValueException('Invalid group existence result'); }
				if ($exists) {
					$found[] = $backend instanceof INamedBackend ? $backend->getBackendName() : '';
				}
			}
			if (count($found) > 1) {
				throw new \UnexpectedValueException('Unreliable group source');
			}
		} catch (\Throwable $e) { throw new PolicyUnavailable('Cannot read group scope source', previous: $e); }
		return $found;
	}
}
