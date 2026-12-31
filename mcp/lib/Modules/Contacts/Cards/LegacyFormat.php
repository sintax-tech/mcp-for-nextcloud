<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use Sabre\VObject\Component\VCard;

/**
 * Recognizes the cards the typed fields and the move refuse: vCard 2.1, and text stored in another encoding.
 *
 * The parser decodes them, but neither their component lists nor their encoded values can be written back or compared
 * with certainty. Plain fields, readings and deletions do not depend on this.
 */
final class LegacyFormat {
	/** Properties that hold a file, the only ones base64 is usual for. */
	private const FILES = ['PHOTO', 'LOGO', 'SOUND', 'KEY'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card parsed contact card
	 * @return bool whether it is a vCard 2.1 or has a property with an encoding other than base64 in a file
	 */
	public static function in(VCard $card): bool {
		if (trim((string)$card->VERSION) === '2.1') {
			return true;
		}
		foreach ($card->children() as $property) {
			$encoding = isset($property['ENCODING']) ? strtoupper(trim((string)$property['ENCODING'])) : '';
			if ($encoding !== '' && !(in_array($property->name, self::FILES, true) && in_array($encoding, ['B', 'BASE64'], true))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param VCard $card parsed contact card
	 * @return void
	 * @throws ToolFailure when the card is in an old format; nothing was written yet
	 */
	public static function refuse(VCard $card): void {
		if (self::in($card)) {
			throw new ToolFailure(Translator::t('This contact is stored in an old vCard format that cannot be moved, or have these fields edited, without the risk of losing data. Nothing was changed. Open the contact in the Contacts app, save it there and try again.'));
		}
	}
}
