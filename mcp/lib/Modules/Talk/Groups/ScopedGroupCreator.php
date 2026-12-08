<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Groups;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;

/** Refuses new identities under a restricted selection, also for internal meeting calls. */
final class ScopedGroupCreator extends GroupCreator {
	/** @param GroupCreator $native existing group effect @param ConversationScope $scope operation snapshot */
	public function __construct(private GroupCreator $native, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function create(string $userId, string $name, array $participantIds): array {
		$this->scope->assertMayCreate($userId);
		return $this->native->create($userId, $name, $participantIds);
	}
}
