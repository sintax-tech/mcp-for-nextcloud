<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Writing;

use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentMessage;
use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;

/** Native writer with restricted admission and no implicit participant creation. */
final class ScopedConversationWriter extends ConversationWriter {
	/**
	 * @param TalkServices $talkServices existing native services
	 * @param ITimeFactory $timeFactory native message clock
	 * @param AttachmentMessage $attachmentMessage existing envelope projection
	 * @param AttachmentAccess $attachmentAccess effective room-share access
	 * @param ConversationScope $scope operation snapshot
	 * @param ConversationAdmission $admission current room and file binding before effects
	 */
	public function __construct(TalkServices $talkServices, ITimeFactory $timeFactory, AttachmentMessage $attachmentMessage, AttachmentAccess $attachmentAccess, private ConversationScope $scope, private ConversationAdmission $admission) {
		parent::__construct($talkServices, $timeFactory, $attachmentMessage, $attachmentAccess);
	}
	/** {@inheritDoc} */
	public function reply(Conversation $conversation, string $userId, string $message, ?int $replyTo = null): array {
		return parent::reply($this->admission->writing($userId, $conversation), $userId, $message, $replyTo);
	}
	/** {@inheritDoc} */
	public function replyMany(Conversation $conversation, string $userId, array $items): array {
		return parent::replyMany($this->admission->writing($userId, $conversation), $userId, $items);
	}
	/** {@inheritDoc} */
	public function quoteTarget(Conversation $conversation, string $userId, int $replyTo): IComment {
		return parent::quoteTarget($this->admission->writing($userId, $conversation), $userId, $replyTo);
	}
	/** {@inheritDoc} */
	public function quoteAttachment(Conversation $conversation, string $userId, int $attachmentId, ?string $caption = null): array {
		return parent::quoteAttachment($this->admission->writing($userId, $conversation), $userId, $attachmentId, $caption);
	}
	/** {@inheritDoc} */
	public function sendText(Conversation $conversation, string $userId, string $message): int {
		return parent::sendText($this->admission->writing($userId, $conversation), $userId, $message);
	}
	/** {@inheritDoc} */
	protected function prepareRoom(string $userId, object $room, object $participants): void {
		if (!$this->scope->restricted($userId)) parent::prepareRoom($userId, $room, $participants);
	}
}
