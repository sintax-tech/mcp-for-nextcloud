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

/** Restricted direct messages only reuse an admitted existing room; contacts for new groups remain closed. */
final class ScopedUserConversationResolver extends UserConversationResolver {
	/**
	 * @param UserConversationResolver $native existing account checks and unrestricted create-or-reuse
	 * @param DirectRoomLookup $lookup pure existing pair lookup
	 * @param ConversationResolver $rooms effective scoped native write resolver
	 * @param ConversationScope $scope current operation policy
	 */
	public function __construct(private UserConversationResolver $native, private DirectRoomLookup $lookup, private ConversationResolver $rooms, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function target(string $userId, string $targetId): DirectContact {
		if ($this->scope->restricted($userId)) $this->existing($userId, $targetId);
		return $this->native->target($userId, $targetId);
	}
	/** {@inheritDoc} */
	public function conversation(string $userId, string $targetId): Conversation {
		if (!$this->scope->restricted($userId)) return $this->native->conversation($userId, $targetId);
		$room = $this->existing($userId, $targetId);
		$this->native->target($userId, $targetId);
		return $room;
	}
	/** {@inheritDoc} */
	public function contacts(string $userId, array $targetIds, bool $nameTheAccount = false): array {
		$this->scope->assertMayCreate($userId);
		return $this->native->contacts($userId, $targetIds, $nameTheAccount);
	}
	/** @param string $actor authenticated caller @param string $target requested peer @return Conversation admitted existing room */
	private function existing(string $actor, string $target): Conversation {
		$token = $this->lookup->token($actor, $target);
		if ($token === null) throw new ConversationAccessException(Messages::conversationNotFound());
		$this->scope->require($actor, $token);
		try { return $this->rooms->resolveForWriting($actor, $token); }
		catch (ConversationAccessException $error) { throw new ConversationAccessException(Messages::conversationNotFound(), $error); }
	}
}
