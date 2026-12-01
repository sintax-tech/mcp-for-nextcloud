<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Joining;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Presentation\{FileJoinMessages, Messages};

/** A native file-room lookup grants neither scope admission nor participation. */
final class FileRoomJoinScope {
	/** @param ConversationScope $scope Current operation's exact token selection. */
	public function __construct(private ConversationScope $scope) {}
	/**
	 * @param string $actor Authenticated actor whose Files access was already admitted.
	 * @param object|null $room Native file room, before probing its participants.
	 * @return object Selected room, without changing the native object or enrolling the actor.
	 * @throws ConversationAccessException Generic absence for missing or excluded rooms under restriction.
	 * @throws PolicyUnavailable When the Talk selection cannot be read.
	 */
	public function require(string $actor, ?object $room): object {
		if ($this->scope->restricted($actor)) {
			if ($room === null) throw new ConversationAccessException(Messages::conversationNotFound());
			$this->scope->require($actor, (string)$room->getToken());
		}
		return $room ?? throw new ConversationAccessException(FileJoinMessages::noConversation());
	}
}
