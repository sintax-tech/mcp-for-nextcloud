<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Platform\Text\VisibleText;

/** Finds the contact an import updates, and refuses an id and a card that do not name the same one, or a UID another address book has. */
final class ImportTarget {
	/**
	 * @param ContactStore $store read-only storage port
	 * @param ContactCard $cards vCard parser
	 */
	public function __construct(private ContactStore $store, private ContactCard $cards) {
	}

	/**
	 * @param AddressBook $book destination address book
	 * @param ImportedCard $card card to import
	 * @param string|null $id UID or object URI sent by the call
	 * @return array{uri:string, etag:string, data:string}|null the contact with the UID of the card, or null for a new one
	 * @throws ToolFailure when the id names another contact, or several contacts have the UID
	 */
	public function find(AddressBook $book, ImportedCard $card, ?string $id): ?array {
		if ($card->generated) {
			return $id === null ? null : throw VCardText::refused(Translator::t('the id “%s” was sent, but the vCard has no UID to compare with it', [VisibleText::markControls($id)]));
		}
		$found = [];
		$named = null;
		foreach ($this->store->cards($book->id) as $row) {
			$same = $this->uid($row['data']) === $card->uid;
			if ($same) {
				$found[] = $row;
			}
			if ($row['uri'] === $id) {
				$named = [$same, $row];
			}
		}
		if ($named !== null) {
			// A URI wins over an equal UID: the id names that contact, whatever the UID of the card looks like.
			return $named[0] ? $named[1] : throw self::mismatch($id, $card->uid);
		}
		if ($id !== null && $id !== $card->uid) {
			throw self::mismatch($id, $card->uid);
		}
		if (count($found) > 1) {
			throw VCardText::refused(Translator::t('more than one contact of this address book has the UID “%s”. Send the contact URI as id', [VisibleText::markControls($card->uid)]));
		}
		return $found === [] ? null : reset($found);
	}

	/**
	 * Refuses a new contact whose UID, sent or generated, an address book of the user already has: two contacts would claim one identity.
	 *
	 * @param list<AddressBook> $books address books the user can read; the accounts catalog is not one of them
	 * @param AddressBook $target destination address book, already searched by {@see self::find()} unless the UID was generated
	 * @param ImportedCard $card card to import
	 * @param bool $named whether the user may know which address book has the UID
	 * @return void
	 * @throws ToolFailure when one of them has the UID; it says nothing of the contact, and names the address book only when allowed
	 */
	public function refuseElsewhere(array $books, AddressBook $target, ImportedCard $card, bool $named): void {
		foreach ($books as $book) {
			if ($book->id === $target->id && !$card->generated) {
				continue;
			}
			foreach ($this->store->withUid($book->id, $card->uid) as $data) {
				// A card nobody can read was still listed under this UID, so it counts.
				if (in_array($this->uid($data), [$card->uid, null], true)) {
					throw VCardText::refused($named
						? Translator::t('the address book “%1$s” already has a contact with the UID “%2$s”. Import it there, or move that contact first',
							[VisibleText::markControls($book->name), VisibleText::markControls($card->uid)])
						: Translator::t('its UID is already in use. Use another UID'));
				}
			}
		}
	}

	/**
	 * @param string $data stored vCard
	 * @return string|null its UID, or null when nobody can read the card; CardDAV still refuses a duplicate
	 */
	private function uid(string $data): ?string {
		try {
			return (string)$this->cards->parse($data)->UID;
		} catch (ToolFailure) {
			return null;
		}
	}

	/**
	 * @param string $id id sent by the call
	 * @param string $uid UID of the card
	 * @return ToolFailure the refusal that names both
	 */
	private static function mismatch(string $id, string $uid): ToolFailure {
		return VCardText::refused(Translator::t('the id “%1$s” and the UID of the card “%2$s” are not the same contact',
			[VisibleText::markControls($id), VisibleText::markControls($uid)]));
	}
}
