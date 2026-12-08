<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Mail's scope answer for native notification objects, bound by MailRegistration without exposing native classes. */
interface MailObjectScope {
	/**
	 * @param string $userId authenticated inbox owner
	 * @param string $objectType quota for an account-wide quota; unknown types are absent under restriction
	 * @param string $objectId canonical native account id, without the account: prefix
	 * @return bool unrestricted legacy visibility, or a quota of an admitted account natively owned by the caller
	 * @throws PolicyUnavailable when policy or native ownership cannot be read
	 */
	public function allows(string $userId, string $objectType, string $objectId): bool;
}
