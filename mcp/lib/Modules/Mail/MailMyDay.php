<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail;

use DateTimeZone;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Locating\MailMessageScope;
use OCA\Mcp\Modules\Mail\Presentation\MailMessageRows;
use OCA\Mcp\Modules\Mail\Presentation\MailRows;
use OCA\Mcp\Modules\Mail\Reading\MailMessageSearch;
use OCA\Mcp\Modules\Mail\Tools\ListMailboxes;
use OCA\Mcp\Platform\MyDay\MyDayMailRead;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Cache-only unread mail summary for routines_my_day: never contacts IMAP, never reads bodies, never changes flags.
 */
final class MailMyDay implements MyDayMailRead {
	/** Most owned mail accounts inspected in one My Day call. */
	public const MAX_ACCOUNTS = 5;
	/** Most inbox folders queried in the message cache in one My Day call. */
	public const MAX_INBOXES = 5;

	public function __construct(
		private ToolAccess $access,
		private MailGateway $gateway,
		private MailMessageGateway $messages,
		private MailMessageSearch $search,
		private MailLinks $links,
		private ITimeFactory $time,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws PolicyUnavailable when the Mail policy or scope cannot be read now
	 */
	public function unread(string $userId, DateTimeZone $timeZone, int $limit): ?array {
		if (!$this->allowed($userId)) {
			return null;
		}
		try {
			$accounts = $this->gateway->accounts($userId);
		} catch (MailUnavailableException) {
			return null;
		}
		$limit = max(1, $limit);
		$countExact = count($accounts) <= self::MAX_ACCOUNTS;
		$messagesPartial = !$countExact;
		$accounts = array_slice($accounts, 0, self::MAX_ACCOUNTS);
		$now = $this->time->getTime();
		$unreadTotal = 0;
		$hasAnyCount = $accounts === [];
		$inboxIds = [];

		foreach ($accounts as $accountRow) {
			try {
				$account = $this->gateway->ownedAccount($userId, $accountRow['id']);
				if ($account === null) {
					$countExact = false;
					$messagesPartial = true;
					continue;
				}
				foreach ($this->messages->mailboxes($userId, $account) as $mailbox) {
					if (MailRows::special((string)$mailbox->getName(), (string)($mailbox->getSpecialUse() ?? '[]')) !== 'inbox') {
						continue;
					}
					$unseen = $mailbox->getUnseen();
					if ($unseen === null) {
						$countExact = false;
					} else {
						$unreadTotal += (int)$unseen;
						$hasAnyCount = true;
					}
					if (MailMessageScope::unreadable($mailbox, $now) === null && count($inboxIds) < self::MAX_INBOXES) {
						$inboxIds[] = (int)$mailbox->getId();
					} else {
						$messagesPartial = true;
					}
				}
			} catch (MailUnavailableException) {
				$countExact = false;
				$messagesPartial = true;
			}
		}

		$rows = new MailMessageRows($timeZone, $this->links);
		$collected = [];
		$seenIds = [];
		$hasMore = false;

		foreach ($inboxIds as $inboxId) {
			try {
				$scope = MailMessageScope::resolve($this->gateway, $this->messages, $userId, null, $inboxId, false, $now);
				$page = $this->search->latestUnread($userId, $scope, $limit);
			} catch (ToolFailure | MailUnavailableException) {
				$messagesPartial = true;
				continue;
			}
			if ($page['hasMore']) {
				$hasMore = true;
			}
			$messagesPartial = $messagesPartial || $page['partial'];
			foreach ($page['messages'] as $message) {
				$id = (int)$message->getId();
				if (isset($seenIds[$id])) {
					continue;
				}
				$seenIds[$id] = true;
				$collected[] = $rows->myDaySummary($message);
			}
		}

		usort($collected, static fn (array $a, array $b): int => $b['sentAt'] <=> $a['sentAt']);
		$kept = array_map(static function (array $row): array {
			unset($row['sentAt']);
			return $row;
		}, array_slice($collected, 0, $limit));

		$unreadCount = $hasAnyCount ? $unreadTotal : null;
		if ($unreadCount !== null && $unreadCount < count($collected)) {
			$unreadCount = count($collected);
			$countExact = false;
		}
		$messagesPartial = $messagesPartial || (!$hasMore && $unreadCount !== null && $unreadCount > count($collected));
		return [
			'unreadCount' => $unreadCount,
			'countExact' => $countExact,
			'messagesPartial' => $messagesPartial,
			'messages' => $kept,
			'truncated' => $messagesPartial || count($collected) > $limit || $hasMore || ($unreadCount !== null && $unreadCount > count($kept)),
		];
	}

	/** @throws PolicyUnavailable when the Mail grant policy cannot be read now */
	private function allowed(string $userId): bool {
		try {
			return $this->access->allowed(ListMailboxes::definition()->toArray(), $userId);
		} catch (GrantUnknown) {
			return false;
		}
	}
}
