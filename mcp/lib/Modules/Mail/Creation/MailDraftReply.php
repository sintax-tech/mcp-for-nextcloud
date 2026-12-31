<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Integration\MailVersionProfile;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages;
use OCA\Mcp\Modules\Mail\Replying\{MailReplyRecipients, MailReplyRequest, MailReplySource};

/** Resolves the scoped original again for preview and confirmation. */
final class MailDraftReply {
	/** @param MailVersionProfile $profile Native reply-draft support. @param MailReplySource $source Scoped original. */
	public function __construct(private MailVersionProfile $profile, private MailReplySource $source) {}

	/** @param array<string,mixed> $arguments Tool arguments. @param string $userId Actor. @return MailDraftRequest Approved draft input. */
	public function prepare(array $arguments, string $userId): MailDraftRequest {
		if (!isset($arguments['reply_to_message_id'])) {
			if (($arguments['reply_all'] ?? false) === true) {
				throw new ArgumentValidationException('Invalid argument: reply_all', 'reply_all', MailDraftMessages::replyAllNeedsOriginal());
			}
			return MailDraftRequest::from($arguments);
		}
		if (!$this->profile->supported()) {
			throw new ToolFailure(MailDraftMessages::threadUnsupported());
		}
		if (($arguments['to'] ?? []) !== []) {
			throw new ArgumentValidationException('Invalid argument: to', 'to', MailDraftMessages::threadRecipients());
		}

		$id = (int)$arguments['reply_to_message_id'];
		$source = $this->source->readOriginal($userId, $id, (int)$arguments['account_id']);
		$request = MailReplyRequest::from(['message_id' => $id] + array_diff_key($arguments, ['attachments' => true]));
		$reply = MailReplyRecipients::of($source['original'], (string)$source['found']['account']->getEMailAddress(), $request);
		['message' => $message, 'mailbox' => $mailbox] = $source['found'];
		$thread = [
			'messageId' => $id,
			'mailboxId' => (int)$mailbox->getId(),
			'uid' => (int)$message->getUid(),
			'generation' => MailCacheGeneration::of($mailbox),
			'inReplyTo' => $source['inReplyTo'],
			'subject' => $source['original']['subject'],
			'from' => $source['original']['from'],
		];
		return MailDraftRequest::from($reply->recipients + ['subject' => $reply->subject] + $arguments)->withThread($thread);
	}
}
