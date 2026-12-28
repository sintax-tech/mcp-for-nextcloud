<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Tools;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Contacts\Presentation\ContactsSchema;
use OCA\Mcp\Modules\Contacts\Reading\ExportAddressBookHandler;

/** `contacts_export_address_book`: every contact of one address book as a single .vcf file. */
final class ExportAddressBook implements Tool {
	/**
	 * @param ExportAddressBookHandler $exports the read
	 */
	public function __construct(
		private ExportAddressBookHandler $exports,
	) {
	}

	/**
	 * @return ToolDefinition the published definition of contacts_export_address_book
	 */
	public static function definition(): ToolDefinition {
		return ContactsSchema::definition(
			'contacts_export_address_book',
			'read',
			'Export every contact of one address book as a single .vcf file, returned as an embedded resource with the number of contacts. '
				. 'An address book over the size limit is refused, never exported in part. The accounts catalog cannot be exported.',
			['addressbook' => ContactsSchema::book()],
			['addressbook'],
		);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the number of contacts and the file
	 * @throws ToolFailure when the address book is not visible, holds a damaged contact or is over the size limit
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->exports->handle($context->userId, $arguments);
	}
}
