<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

/** The one account and folder an approved list belongs to, in the generation the Mail cache has. */
final class MailFlagBatchFolder {
	/**
	 * @param int $accountId Mail account
	 * @param int $mailboxId Mail folder
	 * @param string $generation UIDVALIDITY of the cache
	 * @param string $state plan state of the list in that folder
	 * @param list<string> $labels name of each item for the receipt: its subject, or its id without the right to read
	 * @param bool $named whether the labels carry subjects
	 */
	public function __construct(
		public readonly int $accountId,
		public readonly int $mailboxId,
		public readonly string $generation,
		public readonly string $state,
		public readonly array $labels,
		public readonly bool $named,
	) {
	}
}
