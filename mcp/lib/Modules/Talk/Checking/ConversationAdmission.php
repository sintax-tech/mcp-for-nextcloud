<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Checking;

use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Presentation\Messages;

/** Rechecks a held conversation before restricted effects without widening its file binding. */
final class ConversationAdmission {
	/** @param ConversationScope $scope operation policy @param ConversationResolver $resolver effective scoped native resolver */
	public function __construct(private ConversationScope $scope, private ConversationResolver $resolver) {}
	/**
	 * @param string $actor authenticated caller
	 * @param Conversation $conversation previously resolved room and optional file binding
	 * @return Conversation current writable room; the same object and path when unrestricted
	 * @throws ConversationAccessException the same generic refusal on a changed binding
	 */
	public function writing(string $actor, Conversation $conversation): Conversation {
		if (!$this->scope->restricted($actor)) return $conversation;
		$this->scope->require($actor, $conversation->token());
		$current = $this->resolver->resolveForWriting($actor, $conversation->token());
		if ($current->token() !== $conversation->token() || $current->file?->id !== $conversation->file?->id) {
			throw new ConversationAccessException(Messages::conversationNotFound());
		}
		return $current;
	}
}
