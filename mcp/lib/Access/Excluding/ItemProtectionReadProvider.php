<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventRuleNativeContext, PersonalEventPointer};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Local projection participant of the common personal/admin facades, never another policy engine. The facade owns
 * one underMutex around all participants, checks equal revisions, merges and globally orders/pages their rows.
 * Providers validate their complete bounded document but project only their registered family, without native I/O,
 * nested mutex, mutation, or pagination. Missing families and divergent snapshots fail the complete operation.
 */
interface ItemProtectionReadProvider {
	/** @return string Exactly card, event or occurrence, matching PersonalMarkTarget kinds. */
	public function family(): string;

	/**
	 * The facade revalidates the enabled session and prepares native Calendar facts BEFORE acquiring its mutex.
	 * Context values are internal facts, never client assertions: actor, UID, RID and family must match each target.
	 * The provider rereads only local config and the shared PolicyStateMapper revision under that existing mutex.
	 *
	 * entries contains only the four opaque administrative fields, including personal rules without their owner.
	 * marks contains only this actor's own marks; pointer goes only to the owner and never contributes to identity.
	 * No administrative-protection boolean is inferred for marks without native facts. status covers EVERY requested
	 * target key exactly. Calendar status requires its exact prepared context; missing or inconsistent facts refuse.
	 * markedByYou is exact to the target. Administrative series protection also protects occurrences of that series;
	 * occurrence-specific protection matches that RID. No owner is inferred from the session actor.
	 *
	 * @param string $actorId Revalidated session actor, never an administrator-selected account.
	 * @param list<PersonalMarkTarget> $targets At most 50 targets of this provider's family; empty for pure listing.
	 * @param array<string,EventRuleNativeContext> $contexts Prepared Calendar facts by target key, empty for cards.
	 * @return array{revision:string,entries:list<array{id:string,type:string,rules:int,createdAt:int}>,marks:list<array{id:string,kind:string,createdAt:int,cardId?:string,uid?:string,rid?:string,pointer?:PersonalEventPointer|null}>,status:array<string,array{markedByYou:bool,protectedByAdministrator:bool}>}
	 * @throws PolicyUnavailable On unreadable/invalid local state, indeterminate revision or inconsistent native facts.
	 */
	public function snapshot(string $actorId, array $targets, array $contexts = []): array;
}
