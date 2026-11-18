<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

/** The room of a file the actor may read, with whether they may also write in it now. */
final class FileConversation {
	/**
	 * @param Conversation $conversation room and participant after the read checks of talk_read_messages
	 * @param bool $writable whether the write checks of talk_reply accept it now
	 */
	public function __construct(
		public readonly Conversation $conversation,
		public readonly bool $writable,
	) {
	}
}
