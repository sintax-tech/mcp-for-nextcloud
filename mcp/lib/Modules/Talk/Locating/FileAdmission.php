<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;

/**
 * The Files side of a file conversation: talk.read never implies files.read, so a file is resolved or shown only when
 * the actor also holds files.read, Guests lets them reach Files, and their Files scope can be read. The scope is read
 * before any file lookup, so an unreadable scope is the same 503 for a file that exists and one that does not.
 */
final class FileAdmission {
	/**
	 * @param GrantPolicy $policy grant snapshot of the current operation
	 * @param GuestRestrictions $guests the app boundary the tool registry applies
	 * @param FilesAccessGuard $guard Files scope, Guests external storage, exclusion tags and backups
	 */
	public function __construct(
		private GrantPolicy $policy,
		private GuestRestrictions $guests,
		private FilesAccessGuard $guard,
	) {
	}

	/**
	 * Whether the actor may reach Files in this call; a fresh guard is prepared when they may.
	 *
	 * @param string $userId authenticated actor
	 * @return bool false without files.read or when Guests keeps the actor out of Files
	 * @throws PolicyUnavailable when the grant or the Files scope cannot be read
	 */
	public function allows(string $userId): bool {
		if (!$this->policy->granted($userId, 'files', 'read') || !$this->guests->allowsApp($userId, 'files')) {
			return false;
		}
		$this->guard->clearCache();
		$this->guard->assertScopeReadable();
		return true;
	}

	/**
	 * Reads the actor's Files scope before any conversation or file is looked up, so a scope that cannot be read is
	 * the same 503 for a conversation that exists and for one that does not.
	 *
	 * @return void
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function assertScopeReadable(): void {
		$this->guard->assertScopeReadable();
	}
}
