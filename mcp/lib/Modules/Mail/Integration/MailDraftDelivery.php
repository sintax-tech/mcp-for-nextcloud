<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Mail\MailAttachmentCopies;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Sending\MailSendOutcome;
use OCA\Mcp\Modules\Mail\Sending\MailSendRequest;

/** Stages an approved draft through the same native Outbox path as direct send. */
final class MailDraftDelivery {
	/**
	 * @param MailServices $services Resolves enabled native Mail services.
	 * @param MailSendOutbox $outbox Stages and sends via the native Mail chain.
	 * @param MailAttachmentCopies $copies Creates and verifies Mail's own attachment copies.
	 */
	public function __construct(
		private MailServices $services,
		private MailSendOutbox $outbox,
		private MailAttachmentCopies $copies,
	) {}

	/**
	 * @param string $userId Authenticated actor.
	 * @param int $draftId Scoped cached draft ID.
	 * @param object $account Owned native account.
	 * @param MailSendRequest $message Approved recipients, subject and body.
	 * @param bool $html Native body format.
	 * @param string|null $plainAlternative The original plain-text alternative of an HTML draft.
	 * @param list<array{name:string,mime:string,bytes:string}> $attachments Approved native draft attachments.
	 * @param string|null $parent Parent Message-ID to preserve through the native Outbox.
	 * @return array<string,mixed> Outcome from the native send chain and Outbox.
	 */
	public function deliver(string $userId, int $draftId, object $account, MailSendRequest $message, bool $html, ?string $plainAlternative, array $attachments, ?string $parent = null): array {
		if ($parent !== null && !$this->services->versionProfile()->supported()) {
			throw new ToolFailure(\OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages::threadUnsupported());
		}
		$native = $this->services->outboxService($userId);
		$statuses = $this->services->localMessageStatuses($userId, MailSendOutcome::STATUSES);
		$files = [];
		try {
			foreach ($attachments as $file) {
				$id = $this->copies->create($userId, $file, $file['bytes']);
				$files[] = ['type' => 'local', 'id' => $id];
				if (!$this->copies->verify($userId, $id, $file, $file['bytes'])) {
					throw new ToolFailure(MailSendDraftMessages::attachmentFailed());
				}
			}
		} catch (\Throwable $failure) {
			foreach ($files as $file) {
				try {
					$this->copies->remove($userId, $file['id']);
				} catch (\Throwable) {
					// This is Mail appdata. No user's original file is changed or removed.
				}
			}
			throw new ToolFailure(MailSendDraftMessages::attachmentFailed(), 0, $failure);
		}

		$saved = $this->outbox->stage($userId, $account, $message, $parent, html: $html, attachments: $files, plainAlternative: $plainAlternative);
		$outboxId = (int)$saved->getId();
		try {
			$stored = $native->getMessage($outboxId, $userId);
			$ids = array_map(static fn (object $attachment): int => (int)$attachment->getId(), $stored->getAttachments() ?? []);
			sort($ids);
			$expected = array_column($files, 'id');
			sort($expected);
			if ((int)$stored->getAccountId() !== (int)$account->getId() || $stored->getSendAt() !== null || $ids !== $expected
				|| ($parent !== null && $stored->getInReplyToMessageId() !== $parent)) {
				throw new ToolFailure(MailSendDraftMessages::outboxUnverified());
			}
			$native->handleDraft($account, $draftId);
		} catch (\Throwable $failure) {
			// The unscheduled record may exist. No send request was made.
			throw new UncertainWriteFailure(MailSendDraftMessages::outboxUnverified(), 0, $failure);
		}

		$result = $this->outbox->sendSaved($userId, $account, $stored);
		return ['draftId' => $draftId, 'accountId' => (int)$account->getId()] + MailSendOutcome::of($result, $statuses);
	}
}
