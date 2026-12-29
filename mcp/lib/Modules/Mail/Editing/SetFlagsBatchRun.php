<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Mail\Integration\{MailFlagEvent, MailFlagRefusal, MailFlagSession, MailFlagStore};
use OCA\Mcp\Modules\Mail\Locating\{MailCacheGeneration, MailMessageLocator};
use OCA\Mcp\Modules\Mail\{MailModule, MailUnavailableException};
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailMessages};

/**
 * Marks the messages of one approved list on a single IMAP client, opened with the first message that gets that far.
 * Right before its own change every message needs the MCP grant and scope as stored at that moment, its owner, folder and
 * generation in the Mail cache, and its identity on the server.
 */
final class SetFlagsBatchRun {
	/** The one client of the call. */
	private ?MailFlagSession $session = null;

	/**
	 * @param RenewedAdmission $admission grant and scope, read again before each message
	 * @param MailMessageLocator $locator the user's own messages, within the scope
	 * @param MailFlagStore $store opens the folder on the server
	 * @param MailFlagEvent $events tells the Mail app of each change
	 * @param string $eventClass the Mail app's flag event
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchFolder $folder the approved folder
	 * @param MailFlagBatchRequest $request the approved list
	 * @param SetFlagsBatchOutcome $outcome record of the call
	 */
	public function __construct(
		private RenewedAdmission $admission,
		private MailMessageLocator $locator,
		private MailFlagStore $store,
		private MailFlagEvent $events,
		private string $eventClass,
		private string $userId,
		private MailFlagBatchFolder $folder,
		private MailFlagBatchRequest $request,
		private SetFlagsBatchOutcome $outcome,
	) {
	}

	/**
	 * @param int $index position of the message
	 * @return \Throwable|null why no further message may start, null to go on
	 */
	public function mark(int $index): ?\Throwable {
		try {
			if (!$this->admitted(MailFlagTools::OPERATION)) {
				return new MailAccessRevoked(MailFlagBatchMessages::accessChanged());
			}
			$found = $this->located($this->request->ids[$index]);
			if ($found === null) {
				$this->outcome->receipt->failed($index, MailMessages::messageNotFound());
				return null;
			}
			if (MailCacheGeneration::of($found['mailbox']) !== $this->folder->generation) {
				return MailFlagRefusal::folder();
			}
			$this->session ??= $this->store->open($this->userId, $found['account'], $found['mailbox']);
			$done = $this->session->changeAndCheck($found['message'], $this->request->flags);
		} catch (UncertainWriteFailure $failure) {
			$this->outcome->uncertain($index);
			return $failure;
		} catch (\Throwable $failure) {
			if ($failure instanceof MailFlagRefusal && $failure->about === MailFlagRefusal::MESSAGE) {
				$this->outcome->receipt->failed($index, $failure->getMessage());
				return null;
			}
			return $failure;
		}
		return $this->record($index, $found, $done['changed'], $done['missing']);
	}

	/** @return void logs out of the mail server */
	public function close(): void {
		$this->session?->close();
	}

	/** @return bool whether the receipt may name the messages: the right to read and the scope as stored now; no when the policy cannot tell */
	public function mayName(): bool {
		try {
			return $this->folder->named && $this->admitted('read');
		} catch (\Throwable) {
			return false;
		}
	}

	/** @param string $operation Mail grant @return bool whether the grant and the scope still admit the folder */
	private function admitted(string $operation): bool {
		$account = (string)$this->folder->accountId;
		return $this->admission->admits($this->userId, MailModule::MODULE, $operation,
			[CompositeIdentity::account($account), CompositeIdentity::mailbox($account, (string)$this->folder->mailboxId)]);
	}

	/**
	 * @param int $id message id
	 * @return array{message:object, mailbox:object, account:object}|null the message, null when it left the approved folder
	 */
	private function located(int $id): ?array {
		try {
			$found = $this->locator->locate($this->userId, $id);
		} catch (MailUnavailableException $e) {
			throw $e;
		} catch (ToolFailure) {
			return null;
		}
		return (int)$found['mailbox']->getId() === $this->folder->mailboxId && (int)$found['account']->getId() === $this->folder->accountId ? $found : null;
	}

	/**
	 * @param int $index position of the message
	 * @param array{message:object, mailbox:object, account:object} $found the message
	 * @param array<string, bool> $changed flags asked to change
	 * @param array<string, bool> $missing every asked flag the server does not hold after it
	 * @return \Throwable|null why no further message may start
	 */
	private function record(int $index, array $found, array $changed, array $missing): ?\Throwable {
		$held = array_diff_key($changed, $missing);
		foreach ($held as $flag => $set) {
			try {
				$this->events->dispatch($this->eventClass, $found['account'], $found['mailbox'], $found['message'], $flag, $set);
			} catch (\Throwable) {
				// The server already holds the change; the Mail app catches its cache up at its next synchronization.
				$this->outcome->behind();
			}
		}
		if ($missing === []) {
			$this->outcome->applied($index, $changed);
			return null;
		}
		if (array_keys($missing) === array_keys($changed)) {
			$this->outcome->receipt->failed($index, MailFlagBatchMessages::kept());
			return null;
		}
		// The server answered, so the state is known and the next messages may go on; it only is not the asked one.
		$this->outcome->diverged($index, $held, $missing);
		return null;
	}
}
