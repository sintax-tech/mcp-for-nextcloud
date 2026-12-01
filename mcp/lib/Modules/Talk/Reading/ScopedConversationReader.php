<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Reading;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;

/** Scope before both history lookup and direct internal projections; lists use the injected scoped raw source. */
final class ScopedConversationReader extends ConversationReader {
	/** @param ConversationReader $native existing projections built with scoped candidates/resolver @param ConversationScope $scope current operation policy */
	public function __construct(private ConversationReader $native, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function listConversations(string $userId): array {
		$this->scope->items($userId);
		return $this->native->listConversations($userId);
	}
	/** {@inheritDoc} */
	public function readMessages(string $userId, string $token, int $limit): array {
		$this->scope->require($userId, $token);
		return $this->native->readMessages($userId, $token, $limit);
	}
	/** {@inheritDoc} */
	public function assertReferencesAvailable(string $userId): void {
		$this->scope->items($userId);
		$this->native->assertReferencesAvailable($userId);
	}
	/** {@inheritDoc} */
	public function project(string $userId, string $token, iterable $comments): array {
		$this->scope->require($userId, $token);
		return $this->native->project($userId, $token, $comments);
	}
}
