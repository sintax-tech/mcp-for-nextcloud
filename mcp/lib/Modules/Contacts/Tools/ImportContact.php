<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Contacts\Importing\ImportContactHandler;
use OCA\Mcp\Modules\Contacts\Importing\ImportContactPreview;
use OCA\Mcp\Modules\Contacts\Presentation\ContactsSchema;
use Throwable;

/** `contacts_import_contact`: one whole vCard, as a new contact or in the place of the one with its UID. */
final class ImportContact implements WriteTool {
	/**
	 * @param ImportContactHandler $imports the confirmed write
	 * @param ImportContactPreview $plans the plan of the write
	 */
	public function __construct(
		private ImportContactHandler $imports,
		private ImportContactPreview $plans,
	) {
	}

	/**
	 * @return ToolDefinition the published definition of contacts_import_contact
	 */
	public static function definition(): ToolDefinition {
		return ContactsSchema::definition(
			'contacts_import_contact',
			'edit',
			'Import exactly one raw vCard (3.0 or 4.0) into a writable address book. A UID none of the user\'s address books has creates a contact; '
				. 'one the chosen address book has replaces that whole contact, properties missing from the vCard included, after a verified backup. '
				. 'A damaged card, several cards, an id of another contact or a UID of another address book are refused. Confirm with the plan_state and, for an update, the etag of the plan.',
			['addressbook' => ContactsSchema::book(), 'vcard' => ContactsSchema::vcard(), 'id' => ContactsSchema::importId(),
				'etag' => ContactsSchema::etag(), PlanState::ARGUMENT => PlanState::property()],
			['addressbook', 'vcard'],
			grantAnyOf: ['create', 'edit'],
		);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, with confirm
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the plan when confirm is missing, else the result of the write
	 * @throws ToolFailure when access, the card, the ETag or the shared address book refuses the write
	 * @throws ArgumentValidationException when plan_state, or the ETag of an update, is missing
	 * @throws PlanChanged when the call does not repeat its plan; nothing was written
	 * @throws Throwable when the native write fails without changing anything
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->imports->handle($context->userId, $arguments);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, without confirm
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the plan, with nothing written
	 * @throws ToolFailure when access, the card or the ETag refuses the write
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($context->userId, $arguments);
	}
}
