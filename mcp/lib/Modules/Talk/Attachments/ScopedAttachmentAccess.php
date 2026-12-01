<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Attachments;

use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCP\Share\IShare;

/** Room scope is checked before a room-share lookup, never after its metadata is described. */
final class ScopedAttachmentAccess extends AttachmentAccess {
	/** @param AttachmentAccess $native existing Files/share rules @param ConversationAdmission $admission effective room boundary */
	public function __construct(private AttachmentAccess $native, private ConversationAdmission $admission) {}
	/** {@inheritDoc} */
	public function requireRoomShareOf(Conversation $conversation, string $userId, int $attachmentId): IShare {
		return $this->native->requireRoomShareOf($this->admission->writing($userId, $conversation), $userId, $attachmentId);
	}
	/** {@inheritDoc} */
	public function describe(IShare $share): array { return $this->native->describe($share); }
}
