<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Item protections as the administrator sees them (UI-SC contract v2, agreed with EX-2a/b/c), implemented by a facade
 * that delegates by kind to the EX-2a/b/c services. Entries are opaque: id, stable type, number of RULES and creation of
 * the rule. The types are exactly deck.card.personal and deck.card (EX-2a), personal.uid, admin.uid and admin.owner_uid
 * (EX-2b), occurrence.personal.uid, occurrence.admin.uid and occurrence.admin.owner_uid (EX-2c); the page derives
 * origin and reach from the type alone. Never an account,
 * owner, UID, RID, title, date, participant, link or path, in results, receipts, revisions, undo or logs.
 */
interface ItemProtectionDirectory {
	/**
	 * @param int $page 1 to 10000, at most 50 entries per page
	 * @return array{revision:string, entries: list<array{id:string, type:string, rules:int, createdAt:int}>, totalRules:int, page:int, pageSize:int, hasMore:bool}
	 * @throws InvalidArgumentException for a page out of range
	 * @throws PolicyUnavailable when the protections or the policy cannot be read
	 */
	public function entries(int $page): array;

	/**
	 * @param string $adminId acting administrator
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param AdministrativeItemRule $rule card id, administrative event identity or occurrence reference
	 * @return array{revision:string, receiptId:string|null, changed:bool} an occurrence reference is consumed atomically
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for an unknown, expired or used reference, answered generically
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function addAdministrativeRule(string $adminId, string $expectedRevision, AdministrativeItemRule $rule): array;

	/**
	 * Removes an administrative rule or a personal mark by its entry id.
	 *
	 * @param string $adminId acting administrator
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param string $entryId opaque id from entries()
	 * @return array{revision:string, receiptId:string|null, changed:bool}
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for an unknown entry
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function remove(string $adminId, string $expectedRevision, string $entryId): array;

	/**
	 * Undoes the administrator's own last change; undoing an applied occurrence reference never re-creates it.
	 *
	 * @param string $adminId acting administrator
	 * @param string $receiptId receipt of addAdministrativeRule() or remove()
	 * @return array{revision:string, receiptId:string|null, changed:bool}
	 * @throws InvalidArgumentException for a foreign, expired or reused receipt, or one whose revision moved since it was issued, all
	 *         answered with the same generic refusal (no PolicyConflict of its own)
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function undo(string $adminId, string $receiptId): array;
}
