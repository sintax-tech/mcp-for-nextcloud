<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Presentation\MailSendMessages;
use OCA\Mcp\Modules\Mail\Sending\MailSendRequest;

use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;

/**
 * Sends one message the way the Mail app's own interface does (OutboxController::create(), then send()): the
 * OutboxService saves it as an outgoing LocalMessage with its recipients, without a send time, and its sendMessage() runs
 * the Mail app's send chain on it (Sent folder check, anti-abuse, SMTP, copy to Sent, replied flag), which records the
 * outcome in the message's status. No SMTP, MIME or SQL of its own.
 *
 * Without a send time the message is not one the Mail app's background OutboxWorkerJob picks (LocalMessageMapper::findDue()
 * selects only messages with one), so nothing in the path examined sends it again later; what the user does in the
 * Outbox of Mail afterwards is theirs. A message that is not sent stays in the Outbox, as in the interface; nothing here
 * deletes it.
 *
 * A failure of the save comes before any sending is asked (no sendMessage() call): not sent. A failure of the send may
 * come after the SMTP server accepted the message (an event listener, the database update), so it has no known outcome.
 * The save and the send are called once each; the Mail app's and Horde's own fallbacks inside them stay as they are.
 */
class MailSendOutbox {
	/**
	 * Receives the Mail classes.
	 *
	 * @param MailServices $services resolver of the Mail classes
	 * @return void
	 */
	public function __construct(
		private MailServices $services,
	) {
	}

	/**
	 * Saves the message to the Outbox and sends it.
	 *
	 * @param string $userId authenticated user UID
	 * @param object $account OCA\Mail\Account the user owns
	 * @param MailSendRequest $message the message asked for
	 * @param string|null $inReplyToMessageId the Message-ID of the message a reply answers, null for a new message; the
	 *     Mail app's send sets In-Reply-To and References from it and flags the answered message (mail-reply-path.json)
	 * @return array{status:int|null, raw:string|null, outboxId:int|null, saveSentCopy?:bool} the status the send chain recorded, the message
	 *     as the Mail app built it (null when it did not), and the id of the message in the Outbox
	 * @throws ToolFailure when the save failed (not sent) or the send failed (outcome unknown)
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function send(string $userId, object $account, MailSendRequest $message, ?string $inReplyToMessageId = null): array {
		$saved = $this->stage($userId, $account, $message, $inReplyToMessageId);
		return $this->sendSaved($userId, $account, $saved);
	}

	/**
	 * @param string $userId Authenticated actor.
	 * @param object $account Owned native account.
	 * @param MailSendRequest $message Approved message.
	 * @param string|null $inReplyToMessageId Parent Message-ID for a direct reply.
	 * @param bool $html Whether the approved body is HTML.
	 * @param list<array{type:string,id:int}> $attachments Native copies already verified for the actor.
	 * @param string|null $plainAlternative Existing plain-text alternative when the body is HTML.
	 * @return object Outbox record stored without a scheduled send time.
	 * @throws ToolFailure When staging failed without making a send request.
	 */
	public function stage(string $userId, object $account, MailSendRequest $message, ?string $inReplyToMessageId = null, bool $html = false, array $attachments = [], ?string $plainAlternative = null): object {
		$this->services->versionProfile()->forImap($account);
		$outbox = $this->services->outboxService($userId);
		$local = $this->services->newOutgoingMessage($userId, (int)$account->getId(), $message->subject, $message->body, $inReplyToMessageId);
		if ($html) {
			$local->setBodyPlain($plainAlternative);
			$local->setBodyHtml($message->body);
			$local->setHtml(true);
		}
		try {
			return $outbox->saveMessage($account, $local, $message->outboxRecipients('to'), $message->outboxRecipients('cc'), $message->outboxRecipients('bcc'), $attachments);
		} catch (\Throwable $e) {
			// A failed native save cannot be retried here; it may have written an Outbox record.
			throw new UncertainWriteFailure(MailSendMessages::notSent(), 0, $e);
		}
	}

	/**
	 * @param string $userId Authenticated actor.
	 * @param object $account Owned native account.
	 * @param object $saved Unscheduled Outbox record.
	 * @return array{status:int|null, raw:string|null, outboxId:int|null, saveSentCopy?:bool} Native result.
	 * @throws ToolFailure When the outcome is uncertain.
	 */
	public function sendSaved(string $userId, object $account, object $saved): array {
		$profiled = $this->services->versionProfile()->forImap($account);
		$saveSentCopy = !$profiled || (bool)$account->getMailAccount()->getSaveSentCopy();
		try {
			$result = $this->services->outboxService($userId)->sendMessage($saved, $account);
		} catch (\Throwable $e) {
			throw new UncertainWriteFailure(MailSendMessages::uncertain(), 0, $e);
		}
		$status = $result->getStatus();
		$raw = $result->getRaw();
		$id = $saved->getId();
		return [
			'status' => $status === null ? null : (int)$status,
			'raw' => is_string($raw) && $raw !== '' ? $raw : null,
			'outboxId' => $id === null ? null : (int)$id,
		] + ($profiled ? ['saveSentCopy' => $saveSentCopy] : []);
	}
}
