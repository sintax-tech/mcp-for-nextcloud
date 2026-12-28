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
	 * @param MoveOutcome $outcome where the move ended
	 * @param AddressBook $source source address book
	 * @param AddressBook $target destination address book
	 * @param string $uri contact object URI, the same on both sides
	 * @param string|null $etag ETag of the copy read back from the destination, or null when none was read
	 * @param string $backupPath verified vCard copy in the user's Files
	 * @return array<string, mixed> the outcome and where the contact is now
	 */
	public static function of(MoveOutcome $outcome, AddressBook $source, AddressBook $target, string $uri, ?string $etag, string $backupPath): array {
		$from = VisibleText::markControls($source->name);
		$to = VisibleText::markControls($target->name);
		return [
			'uri' => $uri,
			'etag' => $etag,
			'addressbook' => $target->path,
			'source_addressbook' => $source->path,
			'outcome' => $outcome->value,
			'moved' => $outcome === MoveOutcome::Moved,
			'in_both_addressbooks' => $outcome->inBoth(),
			'backupPath' => $backupPath,
			'message' => match ($outcome) {
				MoveOutcome::Moved => Translator::t('The contact was moved from %s to %s.', [$from, $to]),
				MoveOutcome::CopyDiffers => Translator::t('The move is incomplete: the copy stored in %s is not identical to the contact, so the contact was not removed from %s. It is now in both address books. Nothing was retried or undone. Compare both contacts before deleting one of them.', [$to, $from]),
				MoveOutcome::SourceNotRemoved => Translator::t('The move is incomplete: the contact was created in %s but was not removed from %s, so it is now in both address books. Nothing was retried or undone. Compare both contacts before deleting one of them.', [$to, $from]),
				MoveOutcome::Uncertain => Translator::t('The result of the move could not be confirmed. Look for the contact in %s and in %s before trying again or deleting anything. Nothing was retried or undone.', [$from, $to]),
			},
		];
	}
}
