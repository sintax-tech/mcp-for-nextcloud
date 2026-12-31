<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\CardLines;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Cards\LegacyFormat;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Planning\AddressBookShareNotice;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\Text\VisibleText;

/** Checks the import of one vCard and describes it: a new contact, or every property of the contact it replaces before and after. */
final class ContactImport {
	/**
	 * @param ContactAccess $access collection visibility and write access
	 * @param GrantPolicy $grants the grant of the kind of write the card turns out to be
	 * @param CardReader $reader the checks of the card itself
	 * @param ImportTarget $targets finds the contact the card replaces
	 * @param ImportApproval $approval binds the confirmation to the plan
	 * @param ContactCard $cards vCard parser
	 * @param AddressBookShareNotice $notice notice of an address book owned by somebody else
	 * @param ContactBackup $backup names the folder the copy goes to
	 */
	public function __construct(
		private ContactAccess $access,
		private GrantPolicy $grants,
		private CardReader $reader,
		private ImportTarget $targets,
		private ImportApproval $approval,
		private ContactCard $cards,
		private AddressBookShareNotice $notice,
		private ContactBackup $backup,
	) {
	}

	/**
	 * Resolves the import without writing anything.
	 *
	 * @param string $userId authenticated UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array{book:AddressBook, card:ImportedCard, row:array{uri:string, etag:string, data:string}|null, plan:array<string, mixed>}
	 *     the address book, the card, the contact it replaces and the plan
	 * @throws ToolFailure when the book, the grant, the card, its identity or the ETag refuses the import
	 */
	public function prepare(string $userId, array $arguments): array {
		if ($this->access->isSystemPath($userId, $arguments['addressbook'])) {
			throw new ToolFailure(Translator::t('Account contacts are read-only; ask the administrator.'));
		}
		$book = $this->access->resolve($userId, $arguments['addressbook'], true);
		$card = $this->reader->read($arguments['vcard'], $this->approval->newUid($arguments));
		$row = $this->targets->find($book, $card, $arguments['id'] ?? null);
		if (!$this->grants->granted($userId, 'contacts', $row === null ? 'create' : 'edit')) {
			throw new ToolFailure(CommonMessages::forbidden());
		}
		if (isset($arguments['etag']) && trim($arguments['etag'], '"') !== trim($row['etag'] ?? '', '"')) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		if ($row === null) {
			// Without the read grant, the answer must not tell which address books there are or what they hold.
			$this->targets->refuseElsewhere($this->access->visible($userId), $book, $card, $this->grants->granted($userId, 'contacts', 'read'));
		}
		$plan = [
			'requiresConfirmation' => true,
			'message' => Translator::t('Nothing was changed. Show this plan and ask for explicit confirmation.'),
			'action' => 'contacts_import_contact',
			'import' => $row === null ? 'create' : 'update',
			'addressbook' => VisibleText::fields((array)$book, ['name']),
			'uri' => $row['uri'] ?? null,
			'etag' => $row['etag'] ?? null,
			'before' => null,
			'after' => $this->cards->displayItem($card->card, $card->text),
			'shared' => $this->notice->shared($book, $userId),
			'recoverable' => false,
			'consequence' => Translator::t('Contacts have no native trash or edit history; review the changes carefully.'),
		];
		if ($row !== null) {
			$plan = $this->replacement($row, $card, $book) + $plan;
		}
		$warnings = self::warnings($card);
		$plan += ($warnings === [] ? [] : ['warnings' => $warnings])
			+ [PlanState::ARGUMENT => $this->approval->state($userId, $book, $card, $row['uri'] ?? null, $row['etag'] ?? null)];
		return compact('book', 'card', 'row', 'plan');
	}

	/**
	 * @param array{uri:string, etag:string, data:string} $row contact the card replaces
	 * @param ImportedCard $card card to import
	 * @param AddressBook $book address book of both
	 * @return array<string, mixed> what the plan of an update says besides the plan of a new contact
	 * @throws ToolFailure when the stored contact is in an old format
	 */
	private function replacement(array $row, ImportedCard $card, AddressBook $book): array {
		$old = $this->cards->parse($row['data']);
		LegacyFormat::refuse($old);
		return [
			'before' => $this->cards->displayItem($old, $row['data']),
			'changed_properties' => array_map(static fn (array $names): array => array_map(VisibleText::markControls(...), $names),
				CardLines::difference($row['data'], $card->text)),
			'backup' => [
				'required' => true,
				'directory' => $this->backup->directory($book->name),
				'format' => 'vcf',
				'message' => Translator::t('A verified vCard copy of the current contact will be saved before the import. If the backup fails, nothing will be changed.'),
			],
		];
	}

	/**
	 * @param ImportedCard $card card to import
	 * @return list<array{message:string}> what the person should know about its UID and its text
	 */
	private static function warnings(ImportedCard $card): array {
		$messages = [];
		if ($card->generated) {
			$messages[] = Translator::t('The vCard has no UID; the contact receives the new UID %s.', [$card->uid]);
		} elseif (!UidQuality::uuid($card->uid)) {
			$messages[] = Translator::t('The UID “%s” is not a UUID, so it may not be unique. It is kept as it is.', [VisibleText::markControls($card->uid)]);
		}
		if ($card->rewritten) {
			$messages[] = Translator::t('The server will correct this vCard before storing it, so the stored contact may differ from the text sent.');
		}
		return array_map(static fn (string $message): array => ['message' => $message], $messages);
	}
}
