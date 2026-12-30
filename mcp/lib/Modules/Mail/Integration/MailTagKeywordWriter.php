<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailTagMessages};

/**
 * Mail 6's tagMessages() takes a pooled IMAP client internally. The pool can reset a lost session, so it
 * cannot bind STORE to our validated selection. Use the checked flag session and the native tag cache mapper.
 */
final class MailTagKeywordWriter {
	/** @param MailServices $services Actor-aware native service resolver. */
	public function __construct(private MailServices $services) {}

	/**
	 * @param string $userId Actor.
	 * @param array{account:object,mailbox:object,message:object} $found Admitted message.
	 * @param object $tagsMapper Native actor-scoped catalogue and association reader.
	 * @param array<int,object> $tags Existing tags by ID.
	 * @param list<int> $add Approved additions.
	 * @param list<int> $remove Approved removals.
	 * @return void Verified keywords reconciled to the native cache.
	 */
	public function apply(string $userId, array $found, object $tagsMapper, array $tags, array $add, array $remove): void {
		['account' => $account, 'mailbox' => $mailbox, 'message' => $message] = $found;
		$generation = MailCacheGeneration::of($mailbox) ?? throw new ToolFailure(MailMessages::messageChanged());
		$messageId = (string)$message->getMessageId();
		if (trim($messageId) === '') {
			throw new ToolFailure(MailTagMessages::missingId());
		}
		$changes = [];
		foreach ([...$remove, ...$add] as $id) {
			$keyword = (string)$tags[$id]->getImapLabel();
			if (preg_match('~^[^(){}%*"\\\\\]\x00-\x20\x7f-\xff]+$~D', $keyword) !== 1) {
				throw new ToolFailure(MailTagMessages::invalidKeyword());
			}
			if (in_array(strtolower($keyword), ['$junk', '$notjunk', '$mdnsent', '$forwarded', 'junk', 'notjunk'], true)) {
				throw new ToolFailure(MailTagMessages::reservedKeyword());
			}
			$key = strtolower($keyword);
			if (isset($changes[$key])) {
				throw new ToolFailure(MailTagMessages::duplicateKeyword());
			}
			$changes[$key] = in_array($id, $add, true);
		}
		$mapper = $this->services->messageMapper($userId);
		$session = null;
		try {
			$session = (new MailFlagStore($this->services))->open($userId, $account, $mailbox);
			$session->changeKeywords($message, $changes, $generation);
			try {
				// The native link is shared by the user's copies of this Message-ID. Preserve unrelated links.
				$current = $tagsMapper->getAllTagsForMessages([$message], $userId)[$messageId] ?? [];
				$byId = [];
				foreach ($current as $tag) {
					$byId[(int)$tag->getId()] = $tag;
				}
				foreach ($remove as $id) {
					unset($byId[$id]);
				}
				foreach ($add as $id) {
					$byId[$id] = $tags[$id];
				}
				$updated = clone $message;
				// updateBulk also writes system flags for dirty entities. This is a tag-only update.
				$updated->resetUpdatedFields();
				$updated->setTags(array_values($byId));
				$mapper->updateBulk($account, true, $updated);
			} catch (\Throwable $error) {
				throw new MailTagWriteFailure('Native tag cache could not be confirmed', 0, $error);
			}
		} catch (MailFlagRefusal $error) {
			$message = match ($error->about) {
				MailFlagRefusal::FOLDER => MailMessages::messageChanged(),
				MailFlagRefusal::READ_ONLY => MailTagMessages::readOnly(),
				default => MailTagMessages::unavailable(),
			};
			throw new ToolFailure($message, 0, $error);
		} catch (ToolFailure|MailTagWriteFailure $error) {
			throw $error;
		} catch (\Throwable $error) {
			throw new ToolFailure(MailTagMessages::unavailable(), 0, $error);
		} finally {
			$session?->close();
		}
	}
}
