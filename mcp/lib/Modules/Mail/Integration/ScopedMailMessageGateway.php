<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;

/** Filters native Mail resources before message queries, IMAP search, paging, counters and projections. */
final class ScopedMailMessageGateway extends MailMessageGateway {
	/**
	 * @param MailMessageGateway $native raw message reader, never exposed to tool work
	 * @param MailGateway $accounts raw ownership lookup; policy is applied independently before this lookup
	 * @param MailResourceScope $scope current operation's scope, never cached on the decorator
	 */
	public function __construct(private MailMessageGateway $native, private MailGateway $accounts, private MailResourceScope $scope) {}

	/** {@inheritDoc} */
	public function mailboxes(string $userId, object $account): array {
		$this->scope->assertReadable($userId);
		$id = (int)$account->getId();
		if ((string)$account->getUserId() !== $userId || !$this->ownedAndAllowed($userId, $id)) {
			return [];
		}
		return array_values(array_filter($this->native->mailboxes($userId, $account),
			fn (object $mailbox): bool => (int)$mailbox->getAccountId() === $id
				&& $this->scope->allowsMailbox($userId, $id, (int)$mailbox->getId())));
	}

	/** {@inheritDoc} */
	public function messageIds(string $userId, object $mailbox, object $query, int $limit, ?array $uids): array {
		$this->scope->assertReadable($userId);
		$visible = $this->contextMailbox($userId, $mailbox);
		return $visible === null ? [] : $this->native->messageIds($userId, $visible, $query, $limit, $uids);
	}

	/** {@inheritDoc} */
	public function messages(string $userId, array $ids): array {
		$this->scope->assertReadable($userId);
		return $this->visibleMessages($userId, $this->native->messages($userId, $ids));
	}

	/** {@inheritDoc} */
	public function bodyMatches(string $userId, object $account, object $mailbox, object $query): array {
		$this->scope->assertReadable($userId);
		$visible = $this->contextMailbox($userId, $mailbox);
		if ($visible === null || (string)$account->getUserId() !== $userId
			|| (int)$account->getId() !== (int)$visible->getAccountId()) {
			return [];
		}
		return $this->native->bodyMatches($userId, $account, $visible, $query);
	}

	/** {@inheritDoc} */
	public function message(string $userId, int $messageId): ?object {
		$this->scope->assertReadable($userId);
		$message = $this->native->message($userId, $messageId);
		return $message !== null && $this->mailbox($userId, (int)$message->getMailboxId()) !== null ? $message : null;
	}

	/** {@inheritDoc} */
	public function mailbox(string $userId, int $mailboxId): ?object {
		$this->scope->assertReadable($userId);
		$mailbox = $this->native->mailbox($userId, $mailboxId);
		return $mailbox !== null
			&& $this->scope->allowsMailbox($userId, (int)$mailbox->getAccountId(), (int)$mailbox->getId())
			&& $this->accounts->ownedAccount($userId, (int)$mailbox->getAccountId()) !== null ? $mailbox : null;
	}

	/** {@inheritDoc} */
	public function thread(string $userId, object $account, string $threadRootId): array {
		$this->scope->assertReadable($userId);
		$id = (int)$account->getId();
		if ((string)$account->getUserId() !== $userId || !$this->ownedAndAllowed($userId, $id)) {
			return [];
		}
		return $this->visibleMessages($userId, $this->native->thread($userId, $account, $threadRootId), $id);
	}

	/**
	 * @param string $userId authenticated actor
	 * @param int $accountId actual account of a native mailbox or account
	 * @return bool true only when both MCP scope and native ownership hold
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when policy cannot be read
	 */
	private function ownedAndAllowed(string $userId, int $accountId): bool {
		$owned = $this->accounts->ownedAccount($userId, $accountId);
		if ($owned === null) { return false; }
		if ($this->scope->allowsAccount($userId, $accountId)) { return true; }
		foreach ($this->native->mailboxes($userId, $owned) as $mailbox) {
			if ((int)$mailbox->getAccountId() === $accountId
				&& $this->scope->allowsMailbox($userId, $accountId, (int)$mailbox->getId())) { return true; }
		}
		return false;
	}

	/**
	 * @param string $userId authenticated actor
	 * @param object $mailbox native folder supplied by the work
	 * @return object|null freshly resolved authorized folder, never a folder attached to a different account
	 */
	private function contextMailbox(string $userId, object $mailbox): ?object {
		$visible = $this->mailbox($userId, (int)$mailbox->getId());
		return $visible !== null && (int)$visible->getAccountId() === (int)$mailbox->getAccountId() ? $visible : null;
	}

	/**
	 * @param string $userId authenticated actor
	 * @param list<object> $messages native cached messages, preserving their native order
	 * @param int|null $accountId required account of a thread, null for a multi-account query
	 * @return list<object> messages of owned admitted accounts only, before callers count or slice them
	 */
	private function visibleMessages(string $userId, array $messages, ?int $accountId = null): array {
		$boxes = [];
		$visible = [];
		foreach ($messages as $message) {
			$id = (int)$message->getMailboxId();
			if (!array_key_exists($id, $boxes)) {
				$boxes[$id] = $this->mailbox($userId, $id);
			}
			$mailbox = $boxes[$id];
			if ($mailbox !== null && ($accountId === null || (int)$mailbox->getAccountId() === $accountId)) {
				$visible[] = $message;
			}
		}
		return $visible;
	}
}
