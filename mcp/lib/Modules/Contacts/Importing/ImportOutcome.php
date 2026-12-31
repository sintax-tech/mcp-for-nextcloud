<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;

/** How a confirmed import ended, as read back from the address book. */
enum ImportOutcome: string {
	/** The address book holds the card that was sent. */
	case Imported = 'imported';

	/** The server stored the contact with another text. */
	case StoredDiffers = 'stored_differs';

	/** The write may have taken effect, but the server failed or the contact could not be read back. */
	case Uncertain = 'uncertain';

	/**
	 * @param string $book display name of the address book
	 * @return string what happened, for the person
	 */
	public function message(string $book): string {
		return match ($this) {
			self::Imported => Translator::t('The contact was imported into %s.', [$book]),
			self::StoredDiffers => Translator::t('The contact was imported into %s, but the server stored it with differences from the vCard sent. Check the contact.', [$book]),
			self::Uncertain => Translator::t('The result of the import could not be confirmed. Look for the contact in %s before trying again. Nothing was retried or undone.', [$book]),
		};
	}
}
