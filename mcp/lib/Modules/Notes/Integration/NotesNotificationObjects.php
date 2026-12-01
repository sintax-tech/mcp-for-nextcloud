<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Integration;

use OCA\Mcp\Access\ResourceScope\NotesObjectScope;
use OCA\Mcp\Modules\Notes\Checking\NoteScope;

/**
 * Notes 6.0.2 exposes no verified notification object-to-file contract. Under a Notes restriction an opaque Notes
 * notification therefore cannot prove membership and is omitted, including dismissal; no formatter is consulted.
 */
final class NotesNotificationObjects implements NotesObjectScope {
	/** @param NoteScope $scope Notes-only policy snapshot, independent of Files (D4). */
	public function __construct(private NoteScope $scope) {}

	/** {@inheritDoc} */
	public function allows(string $userId, string $objectType, string $objectId): bool {
		return $this->scope->items($userId) === null;
	}
}
