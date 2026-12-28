<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use Sabre\VObject\Component\VCard;

/** A vCard that passed every check of {@see CardReader}, ready to be planned. */
final readonly class ImportedCard {
	/**
	 * @param string $text the card to store: the text sent, plus the UID when it had none
	 * @param VCard $card the same card, parsed
	 * @param string $uid its UID
	 * @param bool $generated whether the UID was generated because the card had none
	 * @param bool $rewritten whether the server will correct the card and store another text
	 */
	public function __construct(
		public string $text,
		public VCard $card,
		public string $uid,
		public bool $generated,
		public bool $rewritten,
	) {
	}
}
