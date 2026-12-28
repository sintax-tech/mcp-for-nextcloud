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

/** Finds the contact an import updates, and refuses an id and a card that do not name the same one. */
final class ImportTarget {
	/** Longest UID used as the object name of a new contact. */
	private const NAME_MAX = 200;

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
		foreach ($this->store->cards($book->id) as $row) {
			try {
				if ((string)$this->cards->parse($row['data'])->UID === $card->uid) {
					$found[$row['uri']] = $row;
				}
			} catch (ToolFailure) {
				// A card nobody can read has no UID to compare; CardDAV still refuses a duplicate.
				continue;
			}
		}
		if ($id !== null && $id !== $card->uid) {
			return $found[$id] ?? throw self::mismatch($id, $card->uid);
		}
		if (count($found) > 1) {
			throw VCardText::refused(Translator::t('more than one contact of this address book has the UID “%s”. Send the contact URI as id', [VisibleText::markControls($card->uid)]));
		}
		return $found === [] ? null : reset($found);
	}

	/**
	 * @param AddressBook $book destination address book
	 * @param string $uid UID of a contact the address book does not have
	 * @return string object URI for it
	 * @throws ToolFailure when another object already has that URI
	 */
	public function newUri(AddressBook $book, string $uid): string {
		$name = UidQuality::body($uid);
		if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]*$/D', $name) !== 1 || strlen($name) > self::NAME_MAX) {
			$name = hash('sha256', $uid);
		}
		$uri = $name . '.vcf';
		if ($this->store->card($book->id, $uri) !== null) {
			throw VCardText::refused(Translator::t('the address book already has another contact stored as %s', [$uri]));
		}
		return $uri;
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
