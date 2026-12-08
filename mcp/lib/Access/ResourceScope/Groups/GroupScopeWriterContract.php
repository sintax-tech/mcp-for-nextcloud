<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

/** Administrative group-scope command; no UI or route is exposed by GS-0. */
interface GroupScopeWriterContract {
	/**
	 * Saves one GID's restriction on the existing policy transaction. Null removes it, [] denies the family;
	 * selecting a resource never grants access to a member. Only GS-1's code activation may open this command.
	 * @param string $expectedRevision Canonical policy revision of the administrator's page.
	 * @param string $actor Administrator UID, separate from the target GID.
	 * @param string $gid Exact target GID; never materialized as a UID.
	 * @param string $module Registered scope family, with every group consumer active.
	 * @param list<string>|null $items Canonical resource identities, normalized as a distinct set.
	 * @return array{revision:string,changed:bool,receiptId:?string}
	 * @throws \InvalidArgumentException For invalid data or a missing new target group.
	 * @throws \OCA\Mcp\Access\Policy\ScopeInactive Before directory or storage reads while activation is closed.
	 * @throws \OCA\Mcp\Access\Policy\PolicyConflict For a stale policy revision.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable On directory/storage failure or uncertain commit.
	 */
	public function setGroupResourceScope(string $expectedRevision, string $actor, string $gid, string $module, ?array $items): array;
}
