<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\Mcp\Tools\Schema\DavCollectionSchema;
use OCA\Mcp\Mcp\Tools\ToolDefinition;

/**
 * The definitions the Contacts tools publish and the schema fragments several of them repeat. Every definition comes
 * from the shared DAV collection schema, which also adds the plan note and `confirm_shared` to a write; `confirm`
 * itself is published by the registry.
 */
final class ContactsSchema {
	/** Grant module of Contacts tools. */
	public const MODULE = 'contacts';
	/** Required Nextcloud app. */
	public const APP = 'contacts';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $name tool name
	 * @param string $operation grant operation
	 * @param string $description English description for the model, without the plan note of a write
	 * @param array<string, array<string, mixed>> $properties input properties, in published order, without confirm_shared
	 * @param list<string> $required required properties
	 * @param list<string> $grantAllOf further operations of the module the tool also needs
	 * @param list<string>|null $grantAnyOf operations of the module any of which lets the tool be called; the work class checks the one it needs
	 * @return ToolDefinition the definition of one Contacts tool
	 */
	public static function definition(string $name, string $operation, string $description, array $properties, array $required = [],
		array $grantAllOf = [], ?array $grantAnyOf = null): ToolDefinition {
		$definition = DavCollectionSchema::definition(self::MODULE, self::APP, $name, $description, $operation, $properties, $required);
		return new ToolDefinition(
			name: $definition['name'],
			module: $definition['module'],
			operation: $definition['operation'],
			description: $definition['description'],
			inputSchema: $definition['inputSchema'],
			app: $definition['app'],
			grantAnyOf: $grantAnyOf,
			grantAllOf: $grantAllOf,
		);
	}

	/** @return array<string, mixed> the address-book path of a contact tool */
	public static function book(): array {
		return DavCollectionSchema::text('Address book path returned by List address books.', 1, 1024);
	}

	/** @return array<string, mixed> the address-book path a contact moves to */
	public static function targetBook(): array {
		return DavCollectionSchema::text('Destination address book path returned by List address books; it must be writable.', 1, 1024);
	}

	/** @return array<string, mixed> the contact object URI */
	public static function uri(): array {
		return DavCollectionSchema::text('Contact object URI returned by Search contacts.', 1, 255);
	}

	/** @return array<string, mixed> the text of the card to import */
	public static function vcard(): array {
		return DavCollectionSchema::text('Raw text of exactly one vCard, from BEGIN:VCARD to END:VCARD, with its line breaks. It is stored as sent; without a UID it receives a new one.', 1, 524288);
	}

	/** @return array<string, mixed> the contact an import must match */
	public static function importId(): array {
		return DavCollectionSchema::text('Optional UID or contact object URI of the contact the vCard belongs to. A UID in the vCard of another contact is refused.', 1, 255);
	}

	/** @return array<string, mixed> the phone number to convert */
	public static function phone(): array {
		return DavCollectionSchema::text('Phone number as written, with or without spaces, dashes and country code.', 1, 100);
	}

	/** @return array<string, mixed> the country of a phone number without a country code */
	public static function region(): array {
		return ['pattern' => '^[A-Za-z]{2}$'] + DavCollectionSchema::text('Two-letter ISO country code, such as BR, for a number without a country code. '
			. 'Default: the country of the locale the user chose, else the default phone region of the server.', 2, 2);
	}

	/** @return array<string, mixed> the ETag that prevents overwriting a newer change */
	public static function etag(): array {
		return DavCollectionSchema::etag();
	}

	/** @return array<string, array<string, mixed>> the editable contact fields, in published order */
	public static function fields(): array {
		$fields = [];
		foreach (['name', 'organization', 'title', 'note', 'url'] as $field) {
			$fields[$field] = DavCollectionSchema::text(
				'Contact ' . $field . '. Omit to preserve its existing value.',
				$field === 'name' ? 1 : 0,
				$field === 'note' ? 65536 : 1024
			);
		}
		$fields['organization']['description'] = 'Organization company name (first ORG component); '
			. 'existing departments and units are preserved.';
		foreach (['emails', 'phones'] as $field) {
			$fields[$field] = ContactEntrySchema::values($field);
		}
		$fields['addresses'] = ContactEntrySchema::addresses();
		$fields['birthday'] = ContactEntrySchema::birthday();
		$fields['structured_name'] = ContactEntrySchema::structuredName();
		return $fields;
	}
}
