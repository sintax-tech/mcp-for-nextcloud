<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Platform\Text\VisibleText;

/** What a confirmed move says it did: moved, or left in both address books. */
final class ContactMoveReceipt {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param bool $moved whether the source no longer has the contact and the copy was verified
	 * @param AddressBook $source source address book
	 * @param AddressBook $target destination address book
	 * @param string $uri contact object URI, the same on both sides
	 * @param string|null $etag ETag of the verified copy
	 * @param string $backupPath verified vCard copy in the user's Files
	 * @return array<string, mixed> the outcome and where the contact is now
	 */
	public static function of(bool $moved, AddressBook $source, AddressBook $target, string $uri, ?string $etag, string $backupPath): array {
		$from = VisibleText::markControls($source->name);
		$to = VisibleText::markControls($target->name);
		return [
			'uri' => $uri,
			'etag' => $etag,
			'addressbook' => $target->path,
			'source_addressbook' => $source->path,
			'moved' => $moved,
			'in_both_addressbooks' => !$moved,
			'backupPath' => $backupPath,
			'message' => $moved
				? Translator::t('The contact was moved from %s to %s.', [$from, $to])
				: Translator::t('The move is incomplete: the contact was created in %s but was not removed from %s, so it is now in both address books. Nothing was retried or undone. Compare both contacts before deleting one of them.', [$to, $from]),
		];
	}
}
