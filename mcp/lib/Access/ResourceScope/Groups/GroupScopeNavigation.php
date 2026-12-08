<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;

/** Member context for existing collection metadata sources; neither a group rule nor a native resource source. */
final class GroupScopeNavigation {
	/**
	 * @param GroupScopeMember $members Fresh admission on each navigation, readback and confirmation.
	 * @param NativeResourceEnumerator $resources Existing SC-0/SC-DK per-user collection sources.
	 */
	public function __construct(private GroupScopeMember $members, private NativeResourceEnumerator $resources) {}

	/**
	 * @param string $gid Exact group identity.
	 * @param string $memberUid Explicit navigation context, never persisted in a restriction.
	 * @param string $module Scope family.
	 * @param string $search Existing bounded collection name search.
	 * @param int $page Existing 1-based bounded page.
	 * @param string|null $parent Existing Files parent identity.
	 * @return array<string,mixed> Unmodified existing metadata page.
	 */
	public function candidates(string $gid, string $memberUid, string $module, string $search, int $page, ?string $parent): array {
		$this->members->require($gid, $memberUid);
		return $this->resources->candidates($memberUid, $module, $search, $page, $parent);
	}

	/**
	 * @param string $gid Exact group identity.
	 * @param string $memberUid Explicit navigation context.
	 * @param string $module Scope family.
	 * @param list<string> $ids Saved typed identities.
	 * @return list<array<string,mixed>> Visible collection metadata, or only the opaque ID and visibility marker.
	 */
	public function describe(string $gid, string $memberUid, string $module, array $ids): array {
		$this->members->require($gid, $memberUid);
		return array_map(static fn (array $item): array => ($item['found'] ?? false) === true
			? $item : ['id' => $item['id'], 'memberVisible' => false], $this->resources->describe($memberUid, $module, $ids));
	}

	/**
	 * @param string $gid Exact group identity.
	 * @param string $memberUid Explicit navigation context, revalidated even for an empty or unrestricted draft.
	 * @param string $module Scope family.
	 * @param list<string> $ids Canonical draft identities.
	 * @return list<string> IDs this member cannot reach natively; no ACL or sharing is changed.
	 */
	public function inaccessible(string $gid, string $memberUid, string $module, array $ids): array {
		$this->members->require($gid, $memberUid);
		return $this->resources->inaccessible($memberUid, $module, $ids);
	}
}
