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
use OCA\Mcp\Modules\Contacts\Reading\FormatPhoneHandler;

/** `contacts_format_phone`: a phone number in the international E.164 format. */
final class FormatPhone implements Tool {
	/**
	 * @param FormatPhoneHandler $formats the conversion
	 */
	public function __construct(
		private FormatPhoneHandler $formats,
	) {
	}

	/**
	 * @return ToolDefinition the published definition of contacts_format_phone
	 */
	public static function definition(): ToolDefinition {
		return ContactsSchema::definition(
			'contacts_format_phone',
			'read',
			'Convert one phone number to the international E.164 format, such as +5511987654321, before writing it to a contact. '
				. 'Nothing is stored. An invalid number, or one without a country code whose region is not known, is refused. Extensions are not kept.',
			['phone' => ContactsSchema::phone(), 'region' => ContactsSchema::region()],
			['phone'],
		);
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param ToolContext $context who calls
	 * @return array<string, mixed> the number in E.164 and the region used
	 * @throws ToolFailure when the region is unknown or missing, or the number is not valid
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->formats->handle($context->userId, $arguments);
	}
}
