<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

/** Receipt-bound restoration; loads its own revision, validates owner/layer/TTL/use and delegates to the existing engine. */
interface CardProtectionUndo {
	/** @param string $actorId Enabled owner. @param string $receiptId Own live personal receipt.
	 * @return array{revision:string,receiptId:?string,changed:bool} No new undo receipt; CAS against the receipt revision.
	 * @throws \InvalidArgumentException Generic missing/foreign/admin/expired/reused refusal.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Indeterminate storage. @throws \OCA\Mcp\Access\Policy\PolicyConflict A moved revision.
	 */
	public function personal(string $actorId, string $receiptId): array;

	/** @param string $adminId Enabled admitted administrator. @param string $receiptId Own live administrative receipt.
	 * @return array{revision:string,receiptId:?string,changed:bool} Restores only the exact old policy; no native write.
	 * @throws \InvalidArgumentException Generic receipt refusal. @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Indeterminate storage.
	 */
	public function administrative(string $adminId, string $receiptId): array;
}
