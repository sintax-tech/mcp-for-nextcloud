<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

/** The contact fields a create or an edit accepts, by argument name. */
final class ContactFields {
	/** @var list<string> every argument that changes the card, in published order */
	public const NAMES = ['name', 'organization', 'title', 'note', 'url', 'emails', 'phones', 'addresses', 'birthday', 'structured_name'];

	/** @var list<string> fields the reading of one contact carries, and the plan and receipt of a call that sent them; never the search listing */
	public const DETAILS = ['email_details', 'phone_details', 'addresses', 'birthday', 'structured_name'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Drops the details a create, an edit or a deletion did not touch, so its plan and receipt say only what the call is about.
	 *
	 * @param array<string, mixed> $item public fields of a card
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array<string, mixed> the item with only the details the call sent
	 */
	public static function touched(array $item, array $arguments): array {
		return array_diff_key($item, array_diff_key(array_flip(self::DETAILS), self::sent($arguments)));
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array<string, mixed> the details the call is about, by name; a list of plain texts sends none
	 */
	public static function sent(array $arguments): array {
		$sent = array_intersect_key($arguments, array_flip(self::DETAILS));
		foreach (['emails' => 'email_details', 'phones' => 'phone_details'] as $field => $detail) {
			if (array_filter((array)($arguments[$field] ?? []), is_array(...)) !== []) {
				$sent[$detail] = true;
			}
		}
		return $sent;
	}
}
