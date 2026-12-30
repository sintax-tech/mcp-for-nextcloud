<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Mail\Attaching\MailDraftFiles;
use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;
use OCA\Mcp\Modules\Mail\Presentation\MailFileMessages;

/** Saves an attachment-bearing LocalMessage through the installed Mail draft path, then verifies the IMAP copy without ever sending. */
final class MailAttachedDraftStore {
	/** @param MailServices $services Native Mail services. @param MailDraftFiles $files Protected file copies. @param MailDraftAttachmentReceipt $receipt Native IMAP read-back. */
	public function __construct(private MailServices $services, private MailDraftFiles $files, private MailDraftAttachmentReceipt $receipt) {}
	/**
	 * @param string $userId Actor.
	 * @param object $account Owned native account.
	 * @param object $mailbox Its configured Drafts folder.
	 * @param MailDraftRequest $draft Approved message and file snapshots.
	 * @return array<string,mixed> Receipt only after read-back proves the complete attachment set.
	 */
	public function create(string $userId, object $account, object $mailbox, MailDraftRequest $draft): array {
		$profiled = $this->services->versionProfile()->forImap($account);
		$prepared = $this->files->prepare($userId, $draft->attachmentFiles);
		$ids = array_column($prepared, 'localId');
		$attempted = false;
		$failure = null;
		$stage = 'copy';
		$verified = false;
		try {
			$local = $profiled ? null : $this->message($userId, $account, $draft, $prepared);
			$stage = 'before';
			$boundary = $this->receipt->before($userId, $account, $mailbox);
			if ($profiled) {
				$attempted = true;
				(new MailDraftAppend($this->services))->append($userId, $account, $draft, $ids);
			} else {
				$transmission = $this->services->transmission($userId);
				if (!method_exists($transmission, 'saveLocalDraft')) { throw new \RuntimeException('Native attachment draft path unavailable'); }
				$attempted = true;
				$transmission->saveLocalDraft($account, $local);
			}
			if (!$this->receipt->verify($userId, $account, $mailbox, $boundary, $prepared, $draft->body, $profiled ? $draft->subject : null, $draft->thread['inReplyTo'] ?? null)) { throw new \RuntimeException('Unverified native draft'); }
			$verified = true;
		} catch (\Throwable $error) { $failure = $error; }
		$cleaned = $this->files->cleanup($userId, $ids);
		if ($failure !== null) {
			$message = $attempted ? MailFileMessages::uncertain() : ($stage === 'before' ? MailFileMessages::beforeSaveFailed() : MailFileMessages::copyFailed());
			if (!$cleaned) { $message .= ' ' . MailFileMessages::cleanupFailed(); }
			throw $attempted ? new UncertainWriteFailure($message, 0, $failure) : new ToolFailure($message, 0, $failure);
		}
		return ['uid' => null, 'attachmentsVerified' => $verified, 'attachments' => array_map(static function (array $file): array {
			unset($file['localId']);
			return VisibleText::fields($file, ['name']) + VisibleText::displayPath($file['path']);
		}, $prepared)] + ($cleaned ? [] : ['cleanupPending' => true, 'warning' => MailFileMessages::verifiedCleanupPending()]);
	}
	/** @param string $userId Actor. @param object $account Owned account. @param MailDraftRequest $draft Approved draft. @param list<array<string,mixed>> $files Verified native copies. @return object Native LocalMessage with native Recipient and LocalAttachment entities. */
	private function message(string $userId, object $account, MailDraftRequest $draft, array $files): object {
		$local = $this->services->newOutgoingMessage($userId, (int)$account->getId(), $draft->subject, $draft->body);
		$local->setBodyPlain($draft->html ? null : $draft->body);
		$local->setBodyHtml($draft->html ? $draft->body : null);
		$local->setHtml($draft->html);
		$recipientClass = 'OCA\\Mail\\Db\\Recipient';
		$recipients = [];
		foreach ($draft->recipients as $field => $addresses) {
			foreach ($addresses as $address) {
				$recipient = new $recipientClass();
				$recipient->setType(constant($recipientClass . '::TYPE_' . strtoupper($field)));
				$recipient->setEmail($address);
				$recipient->setLabel($address);
				$recipients[] = $recipient;
			}
		}
		$local->setRecipients($recipients);
		$attachments = [];
		foreach ($files as $file) {
			[$attachment, $stored] = $this->services->attachmentService($userId)->getAttachment($userId, $file['localId']);
			if ($attachment->getId() !== $file['localId'] || $attachment->getFileName() !== $file['name'] || $attachment->getMimeType() !== $file['mime']
				|| $stored->getSize() !== $file['size'] || !hash_equals($file['sha256'], hash('sha256', $stored->getContent()))) {
				throw new \RuntimeException('Native attachment changed before draft save');
			}
			$attachments[] = $attachment;
		}
		$local->setAttachments($attachments);
		return $local;
	}
}
