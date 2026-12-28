<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\Mcp\Tools\Schema\DavCollectionSchema;

/** Schema of the contact fields with parts of their own: typed e-mails and phones, addresses, birthday and name parts. */
final class ContactEntrySchema {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $field emails or phones
	 * @return array<string, mixed> a list whose items are a plain value or a value with its types
	 */
	public static function values(string $field): array {
		return [
			'type' => 'array',
			'maxItems' => 50,
			'items' => [
				'type' => ['string', 'object'],
				'minLength' => 1,
				'maxLength' => 1024,
				'properties' => ['value' => DavCollectionSchema::text('Value.', 1, 1024)] + self::description(),
				'required' => ['value', 'types'],
				'additionalProperties' => false,
			],
			'description' => 'Replace the ' . $field . ' in order; existing parameters are preserved. '
				. 'Omit to keep all values, [] to clear them. Each item is a plain string, which changes only the value, '
				. 'or an object {value, types, preferred, label}, as in ' . ($field === 'emails' ? 'email_details' : 'phone_details')
				. ' of Read contact.',
		];
	}

	/** @return array<string, mixed> the postal addresses */
	public static function addresses(): array {
		$parts = [
			'street' => 'Street and number.',
			'postcode' => 'Postal code.',
			'city' => 'City.',
			'region' => 'State or region.',
			'country' => 'Country.',
			'pobox' => 'Post office box.',
		];
		$properties = self::description();
		foreach ($parts as $part => $description) {
			$properties[$part] = DavCollectionSchema::text($description . ' Empty when it has none.', 0, 1024);
		}
		$properties['extended'] = DavCollectionSchema::text('Apartment or suite. Omit to keep the stored one of the same position.', 0, 1024);
		return [
			'type' => 'array',
			'maxItems' => 50,
			'items' => [
				'type' => 'object',
				'properties' => $properties,
				'required' => ['types', ...array_keys($parts)],
				'additionalProperties' => false,
			],
			'description' => 'Replace the postal addresses in order; other parameters are preserved. '
				. 'Omit to keep all addresses, [] to clear them.',
		];
	}

	/** @return array<string, mixed> the birthday, with or without a year */
	public static function birthday(): array {
		return DavCollectionSchema::text('Birthday as YYYY-MM-DD, or --MM-DD when the year is unknown. Omit to keep it, empty to clear it.', 0, 10);
	}

	/** @return array<string, mixed> the parts of the name */
	public static function structuredName(): array {
		$properties = [];
		foreach (['family' => 'Family name.', 'given' => 'Given name.', 'additional' => 'Middle names.',
			'prefix' => 'Title before the name.', 'suffix' => 'Suffix after the name.'] as $part => $description) {
			$properties[$part] = DavCollectionSchema::text($description . ' Omit to keep it.', 0, 1024);
		}
		return [
			'type' => 'object',
			'properties' => $properties,
			'additionalProperties' => false,
			'description' => 'Parts of the name (vCard N). The display name in `name` does not change with them. '
				. 'Omit to keep all parts, {} to clear them.',
		];
	}

	/** @return array<string, array<string, mixed>> what qualifies one e-mail, phone or address */
	private static function description(): array {
		return [
			'types' => [
				'type' => 'array',
				'maxItems' => 10,
				'items' => DavCollectionSchema::text('Type.', 1, 64),
				'description' => 'Types such as home, work, cell, fax or other. [] for none.',
			],
			'preferred' => [
				'type' => 'boolean',
				'description' => 'Mark as the preferred one; needs at least one type. Omit to keep the mark of the same position.',
			],
			'label' => DavCollectionSchema::text('Custom name shown instead of the type. Omit to keep the one of the same position, empty to clear it.', 0, 255),
		];
	}
}
