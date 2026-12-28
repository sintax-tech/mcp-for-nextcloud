<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Tools;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Contacts\Moving\MoveContactHandler;
use OCA\Mcp\Modules\Contacts\Moving\MoveContactPreview;
use OCA\Mcp\Modules\Contacts\Presentation\ContactsSchema;
use RuntimeException;

/** `contacts_move_contact`: one contact from an address book the user can write to another one. */
final class MoveContact implements WriteTool {
	/**
	 * @param MoveContactHandler $moves the confirmed write
	 * @param MoveContactPreview $plans the plan of the write
	 */
	public function __construct(
		private MoveContactHandler $moves,
		private MoveContactPreview $plans,
	) {
	}

	/**
	 * @return ToolDefinition the published definition of contacts_move_contact
	 */
	public static function definition(): ToolDefinition {
		return ContactsSchema::definition(
			'contacts_move_contact',
			'edit',
			'Move a contact to another address book you can write to, keeping its UID. A verified vCard backup is saved in your Files, '
				. 'the contact is created and checked in the destination, and only then removed from the source. '
				. 'If the removal fails, the receipt says the contact is in both address books.',
			['addressbook' => ContactsSchema::book(), 'uri' => ContactsSchema::uri(),
				'target_addressbook' => ContactsSchema::targetBook(), 'etag' => ContactsSchema::etag()],
			['addressbook', 'uri', 'target_addressbook'],
			['create'],
		);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, with confirm
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the plan when confirm is missing, else the result of the write
	 * @throws ToolFailure when access, the ETag or the shared address book refuses the write
	 * @throws RuntimeException when the native write, the backup or the read-back fails
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->moves->handle($context->userId, $arguments);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, without confirm
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the plan, with nothing written
	 * @throws ToolFailure when access or the ETag refuses the write
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($context->userId, $arguments);
	}
}
