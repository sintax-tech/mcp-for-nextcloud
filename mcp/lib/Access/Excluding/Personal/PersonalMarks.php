<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalEventPointer;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * The session owner's own marks (UI-SC contract v2, agreed with EX-2a/b/c), implemented by a facade that delegates by
 * kind to the EX-2a/b/c services, with no new storage. Every method checks $actorId against the enabled session; a
 * mark of another actor, an administrative rule and a foreign, administrative, expired or reused receipt all get the
 * same generic refusal. Unmarking or undoing only returns the actor to the administrative policy in force: no grant,
 * scope or administrative rule changes. A policy failure is PolicyUnavailable, never an empty or permissive answer.
 */
interface PersonalMarks {
	/**
	 * The actor's own marks, newest first. cardId, uid and rid go to the owner only, to read titles again natively. The
	 * list never says whether an administrator also protects an item: without the native context it cannot be decided
	 * (coordinator decision of 01/12/2026); that boolean exists only in status(). An event or occurrence mark carries the
	 * pointer stored with it (calendar and object URI of the event, metadata outside the key), or null for a legacy mark;
	 * it goes to the owner only, to read the title again by that exact pointer.
	 *
	 * @param string $actorId session owner
	 * @param int $page 1 to 10000, at most 50 marks per page
	 * @return array{revision:string, items: list<array{id:string, kind:string, createdAt:int, cardId?:string, uid?:string, rid?:string, pointer?:PersonalEventPointer|null}>, page:int, pageSize:int, hasMore:bool} revision of the same snapshot
	 * @throws InvalidArgumentException for a page out of range
	 * @throws PolicyUnavailable when the marks or the policy cannot be read
	 */
	public function list(string $actorId, int $page): array;

	/**
	 * @param string $actorId session owner
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param PersonalMarkTarget $target item the session selected natively; an event or occurrence carries its native selection
	 * @return array{revision:string, receiptId:string|null, changed:bool} an existing mark is changed false, without receipt
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for an item the session cannot read, or an event or occurrence without its native
	 *         selection, answered like a missing one
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function mark(string $actorId, string $expectedRevision, PersonalMarkTarget $target): array;

	/**
	 * @param string $actorId session owner
	 * @param string $expectedRevision policy revision the page was loaded at
	 * @param string $markId opaque id from list()
	 * @return array{revision:string, receiptId:string|null, changed:bool}
	 * @throws PolicyConflict for a stale revision
	 * @throws InvalidArgumentException for a mark of another actor or an administrative rule, answered like a missing one
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function unmark(string $actorId, string $expectedRevision, string $markId): array;

	/**
	 * Undoes the actor's own last change; the revision recorded in the receipt is checked by compare-and-set, and a
	 * moved revision is refused like any other unusable receipt.
	 *
	 * @param string $actorId session owner
	 * @param string $receiptId receipt of mark() or unmark()
	 * @return array{revision:string, receiptId:string|null, changed:bool}
	 * @throws InvalidArgumentException for a foreign, administrative, expired or reused receipt, or one whose revision moved since it was issued, all
	 *         answered with the same generic refusal (no PolicyConflict of its own)
	 * @throws PolicyUnavailable when the policy cannot be read or written
	 */
	public function undo(string $actorId, string $receiptId): array;

	/**
	 * Booleans for the picker rows; no type, count or origin of an administrative rule. An event or occurrence target
	 * must carry its native selection, as in mark(): the service revalidates session, ACL, CLASS, UID and RID from that
	 * exact source before the policy snapshot and compares the rules in a typed native context (native owner, ORGANIZER
	 * classification, UID, RID). No default, no owner assumed to be the actor, no false by approximation.
	 *
	 * @param string $actorId session owner
	 * @param list<PersonalMarkTarget> $targets at most 50
	 * @return array<string, array{markedByYou:bool, protectedByAdministrator:bool}> by PersonalMarkTarget::key()
	 * @throws InvalidArgumentException for an event or occurrence target without its native selection
	 * @throws PolicyUnavailable when the policy or the native source cannot be read, or the native context diverges;
	 *         never answered as false
	 */
	public function status(string $actorId, array $targets): array;
}
