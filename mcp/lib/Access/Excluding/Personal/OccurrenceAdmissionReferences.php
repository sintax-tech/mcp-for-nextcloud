<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Protection references an owner gives an administrator for one occurrence (UI-SC contract, coordinator decision of
 * 01/12/2026), implemented by EX-2c on the EX-2b envelope. A reference is issued only by the owner's explicit request
 * after a native selection, never when marking or listing; it is opaque and distinct from any mark or receipt id,
 * single use (consumed atomically when the administrator applies it), lives as long as an EX-1 receipt and can be
 * revoked by its owner. The service checks the actor against the enabled session, reopens the native selection and
 * confirms ACL, UID and original RID; the selection DTO proves nothing by itself. Unknown, foreign, expired and used
 * references all get the same generic refusal; the administrator never sees UID, RID or owner.
 */
interface OccurrenceAdmissionReferences {
	/**
	 * @param string $actorId session owner
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param PersonalOccurrenceSelection $selection the occurrence the session just selected natively (EX-2c)
	 * @return array{revision:string, reference:string, expiresAt:int}
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for an occurrence the session cannot read, answered like a missing one
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function issue(string $actorId, string $expectedRevision, PersonalOccurrenceSelection $selection): array;

	/**
	 * @param string $actorId session owner
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param string $reference one of the owner's live references
	 * @return array{revision:string, changed:bool}
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for an unknown, foreign, expired or used reference, answered generically
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function revoke(string $actorId, string $expectedRevision, string $reference): array;

	/**
	 * The owner's live references, to show and revoke on the personal page; uid and rid go to the owner only.
	 *
	 * @param string $actorId session owner
	 * @param int $page 1 to 10000, at most 50 references per page, never truncated silently
	 * @return array{revision:string, items: list<array{reference:string, uid:string, rid:string, createdAt:int, expiresAt:int}>, page:int, pageSize:int, hasMore:bool}
	 * @throws InvalidArgumentException for a page out of range
	 * @throws PolicyUnavailable when the policy cannot be read
	 */
	public function list(string $actorId, int $page = 1): array;
}
