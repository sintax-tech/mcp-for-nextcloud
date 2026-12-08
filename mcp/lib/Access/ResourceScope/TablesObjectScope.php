<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

/** Scope of a native Tables object referenced by an already-owned notification. */
interface TablesObjectScope {
	/** @param string $uid Notification owner. @param string $type Native object type. @param string $id Native object ID. @return bool Whether its current table is admitted. @throws \OCA\Mcp\Access\Policy\PolicyUnavailable If scope/origin is unreadable. */
	public function allows(string $uid, string $type, string $id): bool;
}
