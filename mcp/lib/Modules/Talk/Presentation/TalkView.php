<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};

/** Projects the same admitted Talk unread conversations and messages returned by the read handlers. */
final class TalkView {
	/** Key added under structuredContent when chat views are active. */
	public const KEY = 'talk';
	/** Maximum length kept for a normalized message type label. */
	private const MAX_TYPE_LENGTH = 80;

	/** Static projection only. */
	private function __construct() {
	}

	/** @return ToolUi shared view association for unread conversations and messages */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::TALK_URI, ['model', 'app'], resultKey: self::KEY);
	}

	/** @return ToolUi helper-only visibility for talk_read_messages without binding a template */
	public static function helperUi(): ToolUi {
		return new ToolUi(visibility: ['model', 'app']);
	}

	/**
	 * Projects one admitted page of unread conversations into the view shape.
	 *
	 * @param array<string, mixed> $result unchanged text result envelope
	 * @param array{conversations: list<array<string, mixed>>, nextCursor: string|null} $data admitted unread page
	 * @return array<string, mixed> original text result plus neutralized view projection
	 */
	public static function unread(array $result, array $data): array {
		return $result + [
			'structuredContent' => [
				self::KEY => [
					'mode' => 'unread',
					'conversations' => array_map(self::conversation(...), $data['conversations']),
					'nextCursor' => $data['nextCursor'],
				],
			],
		];
	}

	/**
	 * Projects one admitted page of unread messages into the view shape.
	 *
	 * @param array<string, mixed> $result unchanged text result envelope
	 * @param array{conversation: array{token: string, displayName: string}, lastReadMessage: int, messages: list<array<string, mixed>>, nextCursor: string|null} $data admitted unread messages page
	 * @return array<string, mixed> original text result plus neutralized view projection
	 */
	public static function messages(array $result, array $data): array {
		return $result + [
			'structuredContent' => [
				self::KEY => [
					'mode' => 'messages',
					'conversation' => [
						'token' => (string)$data['conversation']['token'],
						'displayName' => TalkText::line((string)$data['conversation']['displayName']),
					],
					'lastReadMessage' => (int)$data['lastReadMessage'],
					'messages' => array_map(self::message(...), $data['messages']),
					'nextCursor' => $data['nextCursor'],
				],
			],
		];
	}

	/**
	 * Projects one admitted unread conversation row.
	 *
	 * @param array<string, mixed> $row admitted unread conversation
	 * @return array{token: string, displayName: string, type: int, unreadMessages: int, lastActivity: int|null, archived: bool}
	 */
	private static function conversation(array $row): array {
		return [
			'token' => (string)$row['token'],
			'displayName' => TalkText::line((string)$row['displayName']),
			'type' => (int)$row['type'],
			'unreadMessages' => (int)$row['unreadMessages'],
			'lastActivity' => is_int($row['lastActivity'] ?? null) ? $row['lastActivity'] : null,
			'archived' => (bool)$row['archived'],
		];
	}

	/**
	 * Projects one admitted message row with neutralized third-party text.
	 *
	 * @param array<string, mixed> $row admitted Talk message
	 * @return array{id: string, type: string, text: string|null, actorDisplayName: string, timestamp: int, hasAttachment: bool}
	 */
	private static function message(array $row): array {
		return [
			'id' => (string)$row['id'],
			'type' => TalkText::line((string)$row['type'], self::MAX_TYPE_LENGTH),
			'text' => is_string($row['text'] ?? null) ? TalkText::message($row['text']) : null,
			'actorDisplayName' => TalkText::line((string)$row['actorDisplayName']),
			'timestamp' => (int)$row['timestamp'],
			'hasAttachment' => ($row['attachmentId'] ?? null) !== null,
		];
	}
}
