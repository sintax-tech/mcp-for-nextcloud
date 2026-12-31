<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** The plan of `contacts_move_contact`: the contact, both address books, the shared notices and the backup folder. */
final class MoveContactPreview {
	/** @param ContactMove $moves the checks shared with the write */
	public function __construct(private ContactMove $moves) {}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array<string, mixed> the plan; nothing is written
	 * @throws ToolFailure when an address book, the contact or the ETag refuses the move
	 */
	public function plan(string $userId, array $arguments): array {
		return $this->moves->prepare($userId, $arguments)['plan'];
	}
}
