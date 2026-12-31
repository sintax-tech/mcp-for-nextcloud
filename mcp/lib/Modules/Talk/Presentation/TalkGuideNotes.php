<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Mcp\Guide\ToolGuideNote;
use OCA\Mcp\Modules\Talk\Writing\WritePreview;

/** Behaviour notes published in mcp_guide for Talk chat views. */
final class TalkGuideNotes {
	/** Static helper only. */
	private function __construct() {
	}

	/** @return list<string|ToolGuideNote> Talk behaviour and chat view notes */
	public static function notes(): array {
		return [
			'Attaching a file to a conversation requires the source share to allow downloads.',
			new ToolGuideNote(['talk_send_batch'], 'Use talk_send_batch for up to ' . WritePreview::MAX_BATCH . ' text messages in one conversation, in order. Sent messages cannot be undone through the tool. '
				. 'Use the receipt to match sent and failed messages by index. If delivery is uncertain, read the conversation before retrying. '
				. 'Make a fresh plan for confirmed unsent messages only, without resending the whole list.'),
			new ToolGuideNote(
				['talk_list_unread', 'talk_read_unread', 'talk_read_messages'],
				'In compatible chats, talk_list_unread and talk_read_unread can open a read-only Talk view of unread '
				. 'conversations and recent messages. The view may call talk_read_messages for previews without advancing '
				. 'the read marker, opening a lobby or changing notifications. Buttons in the view only send a visible '
				. 'chat request carrying the conversation token; sending a reply in Talk still requires the write plan '
				. 'and confirmation.',
				requiresChatApps: true,
			),
		];
	}
}
