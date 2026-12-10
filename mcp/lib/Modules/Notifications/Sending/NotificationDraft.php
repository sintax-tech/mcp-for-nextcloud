<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

/** The validated plain-text notification one call of notifications_send asks for. */
final class NotificationDraft {
	/**
	 * @param string $subject one line of plain text, never empty
	 * @param string|null $message plain-text body, null when none was given
	 * @param string|null $link absolute URL of this instance, null when none was given
	 */
	public function __construct(
		public readonly string $subject,
		public readonly ?string $message,
		public readonly ?string $link,
	) {
	}
}
