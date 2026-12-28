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

	/** @var list<string> fields only the reading of one contact and the plans carry, never the search listing */
	public const DETAILS = ['email_details', 'phone_details', 'addresses', 'birthday', 'structured_name'];

	/** Constant holder only; never instantiated. */
	private function __construct() {
	}
}
