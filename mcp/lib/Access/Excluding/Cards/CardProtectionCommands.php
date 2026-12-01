<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

use Closure;

/** Card mutations through the existing PolicyWriter engine; session/admin admission belongs to the calling facade. */
interface CardProtectionCommands {
	/** Personal mark addition/removal action in the shared policy engine. */
	public const PERSONAL_UPDATE = 'card_exclusions.personal.update';
	/** Receipt-bound personal mark restoration action. */
	public const PERSONAL_UNDO = 'card_exclusions.personal.undo';
	/** Administrative card rule addition/removal action. */
	public const ADMIN_UPDATE = 'card_exclusions.administrative.update';
	/** Receipt-bound administrative rule restoration action. */
	public const ADMIN_UNDO = 'card_exclusions.administrative.undo';

	/** @param string $expectedRevision Canonical required revision. @param string $actorId Enabled session owner.
	 * @param string $cardId Canonical positive native ID. @param Closure():void $admit Fresh native READ/session check, run before the mutex on every prepare attempt.
	 * @return array{revision:string,receiptId:?string,changed:bool} A no-op has no receipt.
	 * @throws \InvalidArgumentException For unavailable native admission. @throws \OCA\Mcp\Access\Policy\PolicyConflict For stale revision.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable For indeterminate policy; never writes a partial document.
	 */
	public function markPersonal(string $expectedRevision, string $actorId, string $cardId, Closure $admit): array;

	/** @param string $expectedRevision Required revision. @param string $actorId Session owner. @param string $markId Opaque own mark.
	 * @return array{revision:string,receiptId:?string,changed:bool}
	 * @throws \InvalidArgumentException Generic refusal for foreign, administrative or unknown marks.
	 */
	public function unmarkPersonal(string $expectedRevision, string $actorId, string $markId): array;

	/** @param string $expectedRevision Required revision. @param string $adminId Admitted administrator.
	 * @param string $cardId Explicit native ID, never looked up to disclose content to the administrator.
	 * @return array{revision:string,receiptId:?string,changed:bool}
	 */
	public function addAdministrative(string $expectedRevision, string $adminId, string $cardId): array;

	/** @param string $expectedRevision Required revision. @param string $adminId Admitted administrator.
	 * @param string $entryId Opaque administrative rule or personal mark; removes no native card.
	 * @return array{revision:string,receiptId:?string,changed:bool}
	 */
	public function removeAdministrative(string $expectedRevision, string $adminId, string $entryId): array;
}
