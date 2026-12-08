<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Writing;

use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Locating\DirectContact;
use OCA\Mcp\Modules\Talk\Locating\UserConversationResolver;

/** The same preview shapes, with scope checked before descriptions or quoted content. */
final class ScopedWritePreview extends WritePreview {
	/**
	 * @param WritePreview $native existing side-effect-free plans
	 * @param ConversationScope $scope operation snapshot
	 * @param ConversationAdmission $admission current native room and binding
	 * @param UserConversationResolver $users effective scoped direct-conversation resolver
	 */
	public function __construct(private WritePreview $native, private ConversationScope $scope, private ConversationAdmission $admission, private UserConversationResolver $users) {}
	/** {@inheritDoc} */
	public function reply(Conversation $conversation, string $userId, string $message, ?int $replyTo): array {
		return $this->native->reply($this->admission->writing($userId, $conversation), $userId, $message, $replyTo);
	}
	/** {@inheritDoc} */
	public function batch(Conversation $conversation, string $userId, array $items): array {
		return $this->native->batch($this->admission->writing($userId, $conversation), $userId, $items);
	}
	/** {@inheritDoc} */
	public function attach(Conversation $conversation, string $userId, string $path, ?string $caption): array {
		return $this->native->attach($this->admission->writing($userId, $conversation), $userId, $path, $caption);
	}
	/** {@inheritDoc} */
	public function quote(Conversation $conversation, string $userId, int $attachmentId, ?string $caption): array {
		return $this->native->quote($this->admission->writing($userId, $conversation), $userId, $attachmentId, $caption);
	}
	/** {@inheritDoc} */
	public function directMessage(DirectContact $target, string $userId, string $message): array {
		$admitted = $this->scope->restricted($userId) ? $this->users->target($userId, $target->id) : $target;
		return $this->native->directMessage($admitted, $userId, $message);
	}
	/** {@inheritDoc} */
	public function group(string $userId, string $name, array $participants): array {
		$this->scope->assertMayCreate($userId);
		return $this->native->group($userId, $name, $participants);
	}
}
