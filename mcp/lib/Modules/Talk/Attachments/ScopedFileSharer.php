<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Attachments;

use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Locating\Conversation;

/** Scope and current file binding precede both share creation and file metadata in previews. */
final class ScopedFileSharer extends FileSharer {
	/** @param FileSharer $native existing native sharing @param ConversationAdmission $admission effective room boundary */
	public function __construct(private FileSharer $native, private ConversationAdmission $admission) {}
	/** {@inheritDoc} */
	public function attach(Conversation $conversation, string $userId, string $path, ?string $caption = null): array {
		return $this->native->attach($this->admission->writing($userId, $conversation), $userId, $path, $caption);
	}
	/** {@inheritDoc} */
	public function previewFile(Conversation $conversation, string $userId, string $path): array {
		return $this->native->previewFile($this->admission->writing($userId, $conversation), $userId, $path);
	}
}
