<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts;

use OCA\Mcp\Modules\Contacts\Tools\CreateContact;
use OCA\Mcp\Modules\Contacts\Tools\DeleteContact;
use OCA\Mcp\Modules\Contacts\Tools\EditContact;
use OCA\Mcp\Modules\Contacts\Tools\ExportAddressBook;
use OCA\Mcp\Modules\Contacts\Tools\FormatPhone;
use OCA\Mcp\Modules\Contacts\Tools\ImportContact;
use OCA\Mcp\Modules\Contacts\Tools\ListAddressBooks;
use OCA\Mcp\Modules\Contacts\Tools\MoveContact;
use OCA\Mcp\Modules\Contacts\Tools\ReadContact;
use OCA\Mcp\Modules\Contacts\Tools\SearchContacts;

/** The Contacts tools in tools/list order. A new tool goes at the end. */
final class ContactsToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> tool classes, in tools/list order */
	public const TOOLS = [
		ListAddressBooks::class,
		SearchContacts::class,
		ReadContact::class,
		CreateContact::class,
		EditContact::class,
		DeleteContact::class,
		MoveContact::class,
		ImportContact::class,
		ExportAddressBook::class,
		FormatPhone::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'contacts_create_contact' => false,
		'contacts_edit_contact' => false,
		'contacts_delete_contact' => false,
		'contacts_move_contact' => false,
		'contacts_import_contact' => false,
	];

	/** Constant holder only; never instantiated. */
	private function __construct() {
	}
}
