<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Presentation\Messages;

/** Scope before native resolution or lobby maintenance; the decorated resolver retains every native ACL. */
final class ScopedConversationResolver extends ConversationResolver {
	/** @param ConversationResolver $native existing native resolver @param ConversationScope $scope operation's room boundary */
	public function __construct(private ConversationResolver $native, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function resolveForReading(string $userId, string $token): Conversation {
		$this->scope->require($userId, $token);
		return $this->native->resolveForReading($userId, $token);
	}
	/** {@inheritDoc} */
	public function resolveForWriting(string $userId, string $token): Conversation {
		$this->scope->require($userId, $token);
		return $this->native->resolveForWriting($userId, $token);
	}
	/** {@inheritDoc} */
	public function openElapsedLobby(string $userId, Conversation $conversation): void {
		$this->scope->require($userId, $conversation->token());
		if ($this->scope->restricted($userId)) {
			$current = $this->native->resolveForWriting($userId, $conversation->token());
			if ($current->token() !== $conversation->token() || $current->file?->id !== $conversation->file?->id) {
				throw new ConversationAccessException(Messages::conversationNotFound());
			}
			$conversation = $current;
		}
		$this->native->openElapsedLobby($userId, $conversation);
	}
}
