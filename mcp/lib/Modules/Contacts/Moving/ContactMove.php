<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Cards\LegacyFormat;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Modules\Contacts\Planning\AddressBookShareNotice;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\Text\VisibleText;

/** Checks both address books of a move and describes it: the contact, where it leaves, where it goes and who is affected. */
final class ContactMove {
	/**
	 * @param ContactAccess $access collection visibility, write access and contact reader
	 * @param ContactStore $store read-only storage port, to find the contact in the destination
	 * @param ContactCard $cards vCard parser
	 * @param AddressBookShareNotice $notice notice of an address book owned by somebody else
	 * @param ContactBackup $backup names the folder the copy goes to
	 */
	public function __construct(
		private ContactAccess $access,
		private ContactStore $store,
		private ContactCard $cards,
		private AddressBookShareNotice $notice,
		private ContactBackup $backup,
	) {}

	/**
	 * Resolves the move without writing anything.
	 *
	 * @param string $userId authenticated UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array{source:AddressBook, target:AddressBook, row:array{uri:string, etag:string, data:string}, uid:string, plan:array<string, mixed>}
	 *     both address books, the stored contact, its UID and the plan
	 * @throws ToolFailure when a book is hidden, read-only or the same, the contact changed or is in an old format, or the destination already has it
	 */
	public function prepare(string $userId, array $arguments): array {
		foreach (['addressbook', 'target_addressbook'] as $side) {
			if ($this->access->isSystemPath($userId, $arguments[$side])) {
				throw new ToolFailure(Translator::t('Account contacts are read-only; ask the administrator.'));
			}
		}
		$source = $this->access->resolve($userId, $arguments['addressbook'], true);
		$target = $this->access->resolve($userId, $arguments['target_addressbook'], true);
		if ($source->id === $target->id) {
			throw new ToolFailure(Translator::t('The contact is already in this address book. Choose another destination.'));
		}
		$row = $this->access->row($source->id, $arguments['uri']);
		if (isset($arguments['etag']) && trim($arguments['etag'], '"') !== trim($row['etag'], '"')) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		$card = $this->cards->parse($row['data']);
		LegacyFormat::refuse($card);
		$uid = (string)$card->UID;
		$this->assertFree($target, $row['uri'], $uid);
		$plan = [
			'requiresConfirmation' => true,
			'message' => Translator::t('Nothing was changed. Show this plan and ask for explicit confirmation.'),
			'action' => 'contacts_move_contact',
			'addressbook' => VisibleText::fields((array)$source, ['name']),
			'target_addressbook' => VisibleText::fields((array)$target, ['name']),
			'etag' => $row['etag'],
			'before' => $this->cards->displayItem($card, $row['data']),
			'shared' => [...$this->notice->shared($source, $userId), ...$this->notice->shared($target, $userId)],
			'consequence' => Translator::t('The contact is created in the destination and checked there; only then is it removed from the source.'),
			'backup' => [
				'required' => true,
				'directory' => $this->backup->directory($source->name),
				'format' => 'vcf',
				'message' => Translator::t('A verified vCard copy will be saved before the move. If the backup fails, nothing will be moved.'),
			],
		];
		return compact('source', 'target', 'row', 'uid', 'plan');
	}

	/**
	 * Refuses a destination that already holds the contact, under the same object name or the same UID.
	 *
	 * @param AddressBook $target destination address book
	 * @param string $uri contact object URI, kept by the move
	 * @param string $uid contact UID, kept by the move
	 * @return void
	 * @throws ToolFailure when the destination has it
	 */
	private function assertFree(AddressBook $target, string $uri, string $uid): void {
		$taken = $this->store->card($target->id, $uri) !== null;
		foreach ($taken ? [] : $this->store->cards($target->id) as $row) {
			try {
				$taken = (string)$this->cards->parse($row['data'])->UID === $uid;
			} catch (ToolFailure) {
				// A card nobody can read has no UID to compare; CardDAV still refuses a duplicate.
				continue;
			}
			if ($taken) {
				break;
			}
		}
		if ($taken) {
			throw new ToolFailure(Translator::t('The destination address book already has this contact; nothing was moved.'));
		}
	}
}
