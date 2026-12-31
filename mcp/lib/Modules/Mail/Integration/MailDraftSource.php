<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Locating\{MailCacheGeneration, MailMessageLocator};
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Modules\Mail\Sending\MailDraftSnapshot;

/** Reads one native server draft without changing its flags or synchronizing the folder. */
final class MailDraftSource implements MailDraftSnapshot {
	/**
	 * @param MailServices $services Enabled Mail services.
	 * @param MailBodyPreflight $preflight Native UID generation, size and identity checks.
	 * @param MailDraftMime $mime Decoder for the Mail app's source.
	 * @param MailMessageLocator|null $parents Scoped original resolution for threaded drafts.
	 */
	public function __construct(
		private MailServices $services,
		private MailBodyPreflight $preflight,
		private MailDraftMime $mime,
		private ?MailMessageLocator $parents = null,
	) {}

	/** {@inheritDoc} */
	public function read(string $userId, array $found, string $sender): array {
		['account' => $account, 'mailbox' => $mailbox, 'message' => $message] = $found;
		$name = (string)$mailbox->getName();
		$uid = (int)$message->getUid();
		$messageId = $message->getMessageId();
		$generation = MailCacheGeneration::of($mailbox);
		$client = null;
		try {
			if ($generation === null || !is_string($messageId) || $messageId === '') {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			$profiled = $this->services->versionProfile()->forImap($account);
			$reader = $profiled ? $this->services->imapMessageMapper($userId) : $this->services->mailManager($userId);
			$factory = $this->services->clientFactory($userId);
			$client = $profiled ? $factory->getClient($account, false) : $factory->getClient($account);
			if ($this->preflight->uidValidity($client, $name) !== $generation) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			if ($profiled) {
				$client->openMailbox($name, \Horde_Imap_Client::OPEN_READONLY);
			}
			$size = $this->preflight->check($client, $name, $uid, $messageId, $profiled);
			if ($profiled && ($client->currentMailbox() === null || $this->preflight->uidValidity($client, $name) !== $generation)) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			$envelope = $profiled
				? $reader->find($client, $name, $uid, $userId, false)
				: $reader->getImapMessage($client, $account, $mailbox, $uid, false);
			$flags = $envelope->getFlags();
			if (($flags['draft'] ?? false) !== true || ($flags['deleted'] ?? true) !== false
				|| !MailBodyPreflight::sameMessage($messageId, $envelope->getMessageId())
				|| self::addresses($envelope->getFrom()) !== [$sender]) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			if ($profiled && ($client->currentMailbox() === null || $this->preflight->uidValidity($client, $name) !== $generation)) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}
			$raw = $profiled
				? $reader->getFullText($client, $name, $uid, $userId, false)
				: $reader->getSource($client, $account, $name, $uid);
			if (!is_string($raw) || $raw === '' || strlen($raw) > $size || ($profiled && $client->currentMailbox() === null)
				|| $this->preflight->uidValidity($client, $name) !== $generation) {
				throw new ToolFailure(MailSendDraftMessages::unavailable());
			}

		} catch (\Throwable $failure) {
			throw new ToolFailure(MailSendDraftMessages::unavailable(), 0, $failure);
		} finally {
			try {
				$client?->logout();
			} catch (\Throwable) {
				// The native connection may already be gone.
			}
		}

		try {
			$decoded = $this->mime->decode($raw, $messageId, $profiled);
		} catch (ToolFailure $failure) {
			throw $failure;
		} catch (\Throwable $failure) {
			throw new ToolFailure(MailSendDraftMessages::unavailable(), 0, $failure);
		}
		if ($decoded['inReplyTo'] !== null) {
			$this->requireParent($userId, $account, (int)$message->getId(), $decoded['inReplyTo']);
		}
		return [
			'generation' => $generation,
			'digest' => hash('sha256', $raw),
			'fields' => [
				'to' => self::addresses($envelope->getTo()),
				'cc' => self::addresses($envelope->getCC()),
				'bcc' => self::addresses($envelope->getBCC()),
				'subject' => $envelope->getSubject(),
				'body' => $decoded['body'],
				'html' => $decoded['html'],
			],
			'plainAlternative' => $decoded['plainAlternative'],
			'attachments' => $decoded['attachments'],
			'inReplyTo' => $decoded['inReplyTo'],
		];
	}

	/** @param string $userId Actor. @param object $account Native account. @param int $draftId Cached draft. @param string $parent RFC Message-ID. @return void */
	private function requireParent(string $userId, object $account, int $draftId, string $parent): void {
		$mapper = $this->services->messageMapper($userId);
		foreach ($mapper->findByMessageId($account, $parent) as $candidate) {
			$id = (int)$candidate->getId();
			if ($id === $draftId || $this->parents === null) {
				continue;
			}
			try {
				$found = $this->parents->locate($userId, $id);
			} catch (ToolFailure) {
				continue;
			}
			if ((int)$found['account']->getId() === (int)$account->getId()
				&& $found['message']->getMessageId() === $parent) {
				return;
			}
		}
		throw new ToolFailure(MailSendDraftMessages::originalUnavailable());
	}

	/** @param object $addresses Native address list. @return list<string> SMTP addresses. */
	private static function addresses(object $addresses): array {
		$result = [];
		foreach ($addresses->iterate() as $entry) {
			$result[] = (string)$entry->getEmail();
		}
		return $result;
	}
}
