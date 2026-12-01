<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** One shared personal native re-reader; series and occurrence admission must not invent parallel ACL readers. */
interface PersonalEventSource {
	/**
	 * Recheck the enabled session actor, reopen the selected collection/object through the official native read
	 * pipeline, apply native ACL/CLASS and require its UID to equal the exact selected UID. Bypass only MCP filters,
	 * not native permissions. Return original unexpanded ICS and native owner/timezone for the RID consumer to clone
	 * and expand using native Sabre inside selection.query's already bounded N5 window. No native write is allowed.
	 * @param string $actorId Enabled session UID, never an arbitrary requested principal.
	 * @param PersonalEventSelection $selection Exact chosen object and bounded window; no owner/ORGANIZER claims.
	 * @return PersonalEventSnapshot Fresh, actor-readable source facts, for internal admission only.
	 * @throws \InvalidArgumentException Uniformly for foreign session, missing, unreadable or mismatching objects.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable For indeterminate native reads, without raw content/previous exceptions.
	 */
	public function read(string $actorId, PersonalEventSelection $selection): PersonalEventSnapshot;

	/** Reopen a saved owner-only locator without content search, expansion or an invented time window.
	 * @param string $actorId Enabled session UID. @param PersonalEventPointer $pointer Saved collection/object, never proof of access.
	 * @param string $uid Expected identity UID, required to equal the freshly read object.
	 * @return PersonalEventSnapshot Original actor-readable native object and metadata.
	 * @throws \InvalidArgumentException Same generic stale/missing/denied/mismatching refusal.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Indeterminate native failure without previous exceptions.
	 */
	public function readPointer(string $actorId, PersonalEventPointer $pointer, string $uid): PersonalEventSnapshot;
}
