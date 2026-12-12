<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Reading;

use OCA\Mcp\Platform\Text\VisibleText;

use DateTimeInterface;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadCounter;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\FileRoomReference;
use OCA\Mcp\Modules\Talk\Presentation\PageMessages;
use OCA\Mcp\Modules\Talk\TalkModule;
use Throwable;

/**
 * Read-only page of the conversations that still have unread messages.
 *
 * The scan reads the rooms Talk already has. It does not mark anything as read, does not open a lobby and does not
 * rename a conversation. A lobby that bars the caller drops the room before any of its fields are copied or its
 * messages counted. The count is the one Talk shows in its own list, see {@see UnreadCounter}. The page
 * is not a frozen mailbox: a conversation that receives a message can change position, and the cursor only
 * continues after the last row of this page for this same reader.
 */
final class UnreadConversations {
	/** Largest page the tool returns, the bound shared with the published schema. */
	public const MAX_PAGE = 50;

	/** Page size when the caller omits limit. */
	public const DEFAULT_PAGE = 50;

	/** Longest opaque cursor the schema and the decoder accept. */
	public const MAX_CURSOR_LENGTH = UnreadCursor::MAX_LENGTH;

	/**
	 * @param TalkServices $talkServices lazy native Talk services
	 * @param UnreadRoomView $rooms lobby and name, both read from values Talk already stored
	 * @param UnreadCounter $counter unread count and read marker as Talk reports them
	 * @param UnreadCursor $cursor continuation bound to this tool and this reader
	 * @param FileRoomReference $fileRooms the file a file room is bound to, when the reader may see it through Files
	 * @param RoomCandidates $candidates mandatory admitted source, supplied explicitly by composition
	 */
	public function __construct(
		private TalkServices $talkServices,
		private UnreadRoomView $rooms,
		private UnreadCounter $counter,
		private UnreadCursor $cursor,
		private FileRoomReference $fileRooms,
		private RoomCandidates $candidates,
	) {
	}

	/**
	 * Conversations with at least one unread message, most recently active first.
	 *
	 * @param string $userId authenticated reader
	 * @param int $limit page size, between 1 and self::MAX_PAGE
	 * @param string|null $cursor signed nextCursor from the previous page of this same reader, or null to start
	 * @return array{conversations: list<array{token: string, displayName: string, type: int, participantType: int, unreadMessages: int, lastReadMessage: int, archived: bool, lastActivity: int|null, file?: array{fileId: int, name: string, path: string, link: string}}>, nextCursor: string|null}
	 * @throws InvalidArgumentException when the limit or the cursor is not usable
	 * @throws TalkUnavailableException when spreed is unavailable
	 * @throws PolicyUnavailable when a file room is on the page and the Files grant or scope cannot be read
	 */
	public function list(string $userId, int $limit, ?string $cursor): array {
		if ($limit < 1 || $limit > self::MAX_PAGE) {
			throw new InvalidArgumentException(PageMessages::invalidPageLimit());
		}
		$position = $this->cursor->position($cursor, TalkModule::TOOL_LIST_UNREAD, $userId);

		// Resolve lazy admission and native availability before participant or counter services.
		$candidates = [...$this->candidates->forUser($userId)];

		[$rows, $roomsByToken] = $this->countRooms($userId, $candidates);

		usort($rows, static function (array $a, array $b): int {
			$byActivity = ($b['lastActivity'] ?? 0) <=> ($a['lastActivity'] ?? 0);
			return $byActivity !== 0 ? $byActivity : strcmp($a['token'], $b['token']);
		});

		$visible = [];
		foreach ($rows as $row) {
			if ($position !== null && !$this->isAfter($row, $position['activity'], $position['token'])) {
				continue;
			}
			$visible[] = $row;
		}
		$page = array_slice($visible, 0, $limit);
		$last = $page === [] ? null : $page[count($page) - 1];

		return [
			// Only the rooms of this page are asked for their file.
			'conversations' => array_map(fn (array $row): array => $row + $this->fileRooms->project($roomsByToken[$row['token']], $userId), $page),
			'nextCursor' => count($visible) > $limit && $last !== null
				? $this->cursor->next($last['lastActivity'] ?? 0, $last['token'], TalkModule::TOOL_LIST_UNREAD, $userId)
				: null,
		];
	}

	/**
	 * Recent scoped rooms with unread messages, without fetching a file reference or a continuation.
	 *
	 * @param string $userId authenticated reader
	 * @param int $scanLimit maximum number of most recently active rooms to check
	 * @param int $limit maximum unread rooms to return
	 * @return array{conversations:list<array<string,mixed>>, partial:bool}
	 * @throws TalkUnavailableException when spreed is unavailable
	 * @throws PolicyUnavailable when the room scope cannot be read
	 */
	public function forMyDay(string $userId, int $scanLimit, int $limit): array {
		$candidates = [...$this->candidates->forUser($userId)];
		if ($candidates === []) {
			return ['conversations' => [], 'partial' => false];
		}
		usort($candidates, static function (object $a, object $b): int {
			$byActivity = (self::activity($b) ?? 0) <=> (self::activity($a) ?? 0);
			return $byActivity !== 0 ? $byActivity : strcmp((string)$a->getToken(), (string)$b->getToken());
		});
		[$rows, , $partial] = $this->countRooms($userId, array_slice($candidates, 0, $scanLimit), $limit);
		return ['conversations' => $rows, 'partial' => count($candidates) > $scanLimit || $partial];
	}

	/**
	 * @param string $userId authenticated reader
	 * @param iterable<object> $candidates scoped native Talk rooms in read order
	 * @param int|null $limit stop counting once this many unread rooms are found
	 * @return array{list<array<string,mixed>>, array<string,object>, bool} rows, native rooms by token, and incomplete coverage
	 * @throws TalkUnavailableException when the native services or lobby constants are unavailable
	 */
	private function countRooms(string $userId, iterable $candidates, ?int $limit = null): array {
		$participantService = $this->talkServices->participantService($userId);
		$chatManager = $this->talkServices->chatManager($userId);
		$markers = $this->talkServices->unreadMarkers($userId);
		$constants = $this->talkServices->conversationConstants($userId);
		$lobbyNone = $constants['lobbyNone'] ?? null;
		$ignore = $constants['lobbyIgnorePermission'] ?? null;
		$changelog = $constants['changelogType'] ?? null;
		if (!is_int($lobbyNone) || !is_int($ignore) || !is_int($changelog)) {
			throw new TalkUnavailableException();
		}
		$rows = [];
		$roomsByToken = [];
		$partial = false;
		foreach ($candidates as $room) {
			if ($limit !== null && count($rows) === $limit) {
				$partial = true;
				break;
			}
			try {
				$participant = $participantService->getParticipant($room, $userId, false);
			} catch (TalkUnavailableException $e) {
				throw $e;
			} catch (Throwable) {
				$partial = true;
				continue;
			}
			// The lobby decision comes before any field is copied: a barred room contributes nothing.
			if ($this->rooms->barred($room, $participant, $lobbyNone, $ignore)) {
				continue;
			}
			$attendee = $participant->getAttendee();
			$counted = $this->counter->count($room, $attendee, $chatManager, $userId, $markers);
			if ($counted === null) {
				$partial = true;
				continue;
			}
			if ($counted['unread'] < 1) {
				continue;
			}
			$roomsByToken[(string)$room->getToken()] = $room;
			$rows[] = [
				'token' => (string)$room->getToken(),
				'displayName' => VisibleText::markControls($this->rooms->displayName($room, $userId, $changelog, $participantService)),
				'type' => (int)$room->getType(),
				'participantType' => (int)$attendee->getParticipantType(),
				'unreadMessages' => $counted['unread'],
				'lastReadMessage' => $counted['lastRead'],
				'archived' => (bool)$attendee->isArchived(),
				'lastActivity' => self::activity($room),
			];
		}
		return [$rows, $roomsByToken, $partial];
	}

	/**
	 * @param object $room scoped native Talk room
	 * @return int|null timestamp of the room's last activity when known
	 */
	private static function activity(object $room): ?int {
		$activity = $room->getLastActivity();
		return $activity instanceof DateTimeInterface ? $activity->getTimestamp() : null;
	}

	/**
	 * Whether this row sorts strictly after the cursor in the page order.
	 *
	 * @param array{token: string, lastActivity: int|null} $row one visible conversation
	 * @param int $activity activity the cursor continues after
	 * @param string $token token the cursor continues after
	 */
	private function isAfter(array $row, int $activity, string $token): bool {
		$rowActivity = $row['lastActivity'] ?? 0;
		if ($rowActivity !== $activity) {
			return $rowActivity < $activity;
		}
		return strcmp($row['token'], $token) > 0;
	}
}
