<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\Modules\Contacts\Backup\ContactBackupText;

/** What the Contacts schemas cannot say, for mcp_guide: the address books and accounts, the plan first, and the permanent deletion. */
final class ContactsGuideNotes {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Describes the confirmation workflow, data protection and recovery limitations.
	 *
	 * @return list<string> behaviour notes of the Contacts tools, in English
	 */
	public static function notes(): array {
		return [
			'When the administrator enables chat views and the client supports MCP Apps, the chat can display the contact write plan and its receipt with the same visible contact fields. Ask for approval in chat.',
			'List address books first; your own and shared address books are exposed, plus the '
				. 'read-only accounts catalog when the admin allows it. Searching without an address '
				. 'book also covers the accounts of the instance (colleagues, with a term of at least 2 '
				. 'characters, following the admin user-enumeration settings); each account result has '
				. 'accountId, the ID to use for invitations. Use users_search to look for accounts only. '
				. 'Account contacts can never be created, edited or deleted.',
			'Search an address book to obtain contact object URIs, then read a contact before '
				. 'editing it. Unknown vCard properties are preserved; the preview includes every '
				. 'property before and after.',
			'Writes first show a plan without changing anything. Wait for an explicit yes, repeat '
				. 'with confirm=true, and acknowledge another owner with confirm_shared=true. '
				. 'Creating a contact repeats the plan_state of that plan: it carries the UID that is stored. The '
				. 'optional etag prevents overwriting a newer edit.',
			'emails and phones accept plain strings, which change only the value and keep the types, or objects with value, types, '
				. 'preferred and label. Read contact returns the plain values in emails and phones, and the objects in email_details '
				. 'and phone_details. Lists are replaced in order: send every entry that must stay. preferred needs at least one type.',
			'addresses, birthday and structured_name follow the same rule as the other fields: omitted keeps the value, an empty '
				. 'value clears it. A birthday without a year is --MM-DD, both when reading and when writing. structured_name '
				. '(family, given, additional, prefix, suffix) and name, the display name, are independent.',
			'Moving a contact needs the edit and the create permission of Contacts and write access to both address books. The UID '
				. 'and every property stay the same. After ' . ContactBackupText::destination() . 'the contact is created in the '
				. 'destination. When the original cannot be removed, the receipt has in_both_addressbooks=true: tell the user, '
				. 'and do not repeat the move.',
			'Exporting returns the whole address book as one .vcf file inside the answer, with the number of contacts. Over the size '
				. 'limit the administrator sets for files in an answer nothing is exported: use the Contacts app.',
			'Importing takes the raw text of exactly one vCard 3.0 or 4.0 and stores it as sent. The UID decides: a UID the address '
				. 'book does not have creates a contact (create permission); an existing one replaces that whole contact (edit '
				. 'permission), so a property missing from the vCard is removed. Repeat the plan_state of the plan and, for an update, '
				. 'its etag. ' . ucfirst(ContactBackupText::destination()) . 'the update is written. A receipt with outcome stored_differs or '
				. 'uncertain asks to check the contact; do not repeat the import. '
				. 'A new contact is refused when another address book you can read, shared ones included, already has its UID; the answer names '
				. 'that address book, or only says that the UID is in use when you may not read contacts. Imports of the same UID run one at a '
				. 'time, which needs native Nextcloud file locking; another CardDAV client is not part of that and can still store the UID at '
				. 'that very moment. The accounts catalog is not searched. Photos, logos, '
				. 'sounds and keys must be embedded. Nextcloud checks the etag before it writes, not in the same step, so an edit another '
				. 'client saves at that very moment can still be replaced and is not in the backup.',
			'Format phone number returns one number in E.164 (+ and country code, digits only) and stores nothing: write the result with Edit '
				. 'contact. Without region, a number without a country code uses the country of the locale you chose in the personal '
				. 'settings, else the default phone region of the server; region and region_source say which one was used, and are null when '
				. 'the number has its own country code. Extensions are dropped, so keep them in the label or the note.',
			'Contact backups need native Nextcloud file locking and refuse if the chosen file name becomes occupied.',
			'Contact deletion is PERMANENT in Nextcloud: there is no contact trash. After '
				. ContactBackupText::destination()
				. 'native CardDAV DELETE. Backup failure prevents deletion; the result gives the backup '
				. 'path. Import the .vcf through Contacts to recover it.',
			'These tools are hidden when the Contacts app is disabled. Writing grants start disabled.',
		];
	}
}
