<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;

/** Stages a Mail 6 draft and explicitly appends it through the DraftsService. */
final class MailDraftAppend {
	/** @param MailServices $services Native Mail access. */
	public function __construct(private MailServices $services) {}

	/**
	 * @param string $userId Actor.
	 * @param object $account Owned native account.
	 * @param MailDraftRequest $draft Approved recipients and sanitized content.
	 * @param list<int> $attachments Verified native attachment copies.
	 * @return void The native APPEND path discards the server's UID.
	 */
	public function append(string $userId, object $account, MailDraftRequest $draft, array $attachments = []): void {
		$service = $this->services->draftsService($userId);
		$message = $this->services->newOutgoingMessage($userId, (int)$account->getId(), $draft->subject, $draft->body);
		$message->setType($message::TYPE_DRAFT);
		// A retained record goes to the user's Drafts, where they can inspect it. Exclude it from the background mover.
		$message->setFailed(true);
		if ($draft->html) {
			$message->setBodyPlain(null);
			$message->setBodyHtml($draft->body);
			$message->setHtml(true);
		}
		$recipients = static fn (string $field): array => array_map(
			static fn (string $address): array => ['email' => $address, 'label' => $address],
			$draft->recipients[$field],
		);
		$files = array_map(static fn (int $id): array => ['type' => 'local', 'id' => $id], $attachments);
		$saved = $service->saveMessage($account, $message, $recipients('to'), $recipients('cc'), $recipients('bcc'), $files);
		$service->sendMessage($saved, $account);
	}
}
