<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk;

use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkMyDayQuery;
use OCA\Mcp\Modules\Talk\Reading\UnreadConversations;
use OCA\Mcp\Modules\Talk\Reading\UnreadMessages;
use OCA\Mcp\Modules\Talk\Tools\ListUnread;
use OCA\Mcp\Platform\MyDay\MyDayTalkRead;
use OCP\IUserManager;

/**
 * Read-only unread Talk summary for routines_my_day with bounded mention inspection; never marks read or opens lobbies.
 */
final class TalkMyDay implements MyDayTalkRead {
	/** Most unread conversations listed from Talk in one My Day call. */
	public const MAX_CONVERSATIONS = 10;
	public const MAX_SCANNED_ROOMS = 20;
	/** Most unread conversations whose messages are inspected for mentions. */
	public const MAX_INSPECTED_ROOMS = 5;
	/** Most unread messages inspected per conversation. */
	public const MAX_MESSAGES_PER_ROOM = 5;

	public function __construct(
		private ToolAccess $access,
		private UnreadConversations $unread,
		private UnreadMessages $messages,
		private IUserManager $users,
		private TalkMyDayQuery $query,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws PolicyUnavailable when the Talk policy or scope cannot be read now
	 */
	public function unread(string $userId, int $limit): ?array {
		if (!$this->allowed($userId)) {
			return null;
		}
		try {
			$list = $this->unread->forMyDay($userId, $this->query, self::MAX_SCANNED_ROOMS, self::MAX_CONVERSATIONS);
		} catch (TalkUnavailableException) {
			return null;
		}
		$limit = max(1, $limit);
		$conversations = $list['conversations'];
		$conversationsExact = !$list['partial'];
		$mentionScanLimited = !$conversationsExact || count($conversations) > self::MAX_INSPECTED_ROOMS;
		$displayName = trim((string)($this->users->get($userId)?->getDisplayName() ?? ''));
		$mentionCount = 0;
		$items = [];

		foreach ($conversations as $index => $room) {
			$roomMentions = 0;
			$preview = null;
			$author = null;
			$inspected = $index < self::MAX_INSPECTED_ROOMS;
			if ($inspected) {
				try {
					$page = $this->messages->recent($userId, $room['token'], self::MAX_MESSAGES_PER_ROOM, $this->query);
				} catch (ConversationAccessException) {
					$mentionScanLimited = true;
					$inspected = false;
					$page = null;
				} catch (TalkUnavailableException) {
					return null;
				}
				if ($page !== null) {
					if ($page['partial'] || count($page['messages']) < (int)$room['unreadMessages']) {
						$mentionScanLimited = true;
					}
					[$roomMentions, $author, $preview] = self::inspectMessages($page['messages'], $userId, $displayName);
					$mentionCount += $roomMentions;
				}
			}
			$items[] = [
				'roomName' => (string)$room['displayName'],
				'unreadCount' => (int)$room['unreadMessages'],
				'mentions' => $roomMentions,
				'inspected' => $inspected,
				'author' => $author,
				'preview' => $preview,
				'lastActivity' => $room['lastActivity'],
			];
		}

		usort($items, static function (array $a, array $b): int {
			$byMention = ($b['mentions'] > 0) <=> ($a['mentions'] > 0);
			if ($byMention !== 0) {
				return $byMention;
			}
			return ($b['lastActivity'] ?? 0) <=> ($a['lastActivity'] ?? 0);
		});

		$kept = array_map(static function (array $row): array {
			unset($row['lastActivity']);
			return $row;
		}, array_slice($items, 0, $limit));

		return [
			'unreadConversations' => count($conversations),
			'conversationsExact' => $conversationsExact,
			'mentionCount' => $mentionCount,
			'mentionScanLimited' => $mentionScanLimited,
			'conversations' => $kept,
			'truncated' => count($items) > $limit || !$conversationsExact,
		];
	}

	/** @throws PolicyUnavailable when the Talk grant policy cannot be read now */
	private function allowed(string $userId): bool {
		try {
			return $this->access->allowed(ListUnread::definition()->toArray(), $userId);
		} catch (GrantUnknown) {
			return false;
		}
	}

	/**
	 * Scans bounded unread messages for mentions of the actor and selects the most relevant preview snippet.
	 *
	 * @param list<array<string, mixed>> $messages projected unread messages, oldest first
	 * @return array{0: int, 1: string|null, 2: string|null} mention count, author display name, message snippet
	 */
	private static function inspectMessages(array $messages, string $userId, string $displayName): array {
		$mentions = 0;
		$mentionAuthor = null;
		$mentionPreview = null;
		$latestAuthor = null;
		$latestPreview = null;

		foreach ($messages as $message) {
			$text = $message['text'] ?? null;
			if (!is_string($text) || trim($text) === '') {
				continue;
			}
			$actorId = (string)($message['actorId'] ?? '');
			if ($actorId === $userId) {
				continue;
			}
			$actorName = (string)($message['actorDisplayName'] ?? '');
			$author = $actorName !== '' ? $actorName : $actorId;
			$latestAuthor = $author !== '' ? $author : null;
			$latestPreview = $text;
			if (self::mentionsActor($text, $userId, $displayName)) {
				$mentions++;
				$mentionAuthor = $latestAuthor;
				$mentionPreview = $text;
			}
		}

		return $mentions > 0
			? [$mentions, $mentionAuthor, $mentionPreview]
			: [0, $latestAuthor, $latestPreview];
	}

	private static function mentionsActor(string $text, string $userId, string $displayName): bool {
		$targets = [preg_quote($userId, '/'), '"' . preg_quote($userId, '/') . '"', 'all'];
		if ($displayName !== '' && strcasecmp($displayName, $userId) !== 0) {
			$targets[] = '"' . preg_quote($displayName, '/') . '"';
			if (!preg_match('/\s/u', $displayName)) {
				$targets[] = preg_quote($displayName, '/');
			}
		}
		$pattern = '/(?:^|[\s(\[{,:;])@(?:' . implode('|', $targets) . ')(?=$|[\s)\]},.:;!?])/iu';
		return preg_match($pattern, $text) === 1;
	}
}
