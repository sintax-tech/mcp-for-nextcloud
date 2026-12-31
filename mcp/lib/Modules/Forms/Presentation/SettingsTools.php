<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Modules\Forms\Settings\SettingsInput;

/** Describes the three independent, closed settings schemas. */
final class SettingsTools {
	/** @return list<array<string,mixed>> settings tool definitions */
	public static function definitions(): array {
		return [
			self::row(SettingsInput::CONFIGURE, 'Configure the provided fields of an editable form. Dates use RFC 3339 with a timezone, or null to clear. Changing the title can rename the upload folder.'),
			self::row(SettingsInput::STATE, 'Open, close, archive or reactivate one form. Only the owner can archive or take a form out of the archive. Reactivating leaves it closed. Open it in a separate confirmed step to accept responses.'),
			self::row(SettingsInput::EMAIL, 'Configure the recipient question, subject, body and enabled flag of confirmation emails for future responses.'),
		];
	}

	/** @return array<string,mixed> operation metadata and closed input schema */
	private static function row(string $tool, string $description): array {
		$properties = ['form_id' => FormsSchema::id()];
		foreach (SettingsInput::fields($tool) as $key) {
			$properties[$key] = match ($key) {
				'state' => ['type' => 'string', 'enum' => array_keys(SettingsInput::STATES)],
				'max_submissions', 'recipient_question_id' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 2147483647],
				'opens', 'expires' => ['type' => ['string', 'null'], 'maxLength' => 25, 'description' => 'RFC 3339 timestamp with seconds and an explicit timezone, or null to clear it.'],
				'title', 'description', 'submission_message', 'subject', 'body' => ['type' => 'string', 'maxLength' => SettingsInput::TEXT_LIMITS[$key], 'minLength' => $key === 'title' ? 1 : 0],
				default => ['type' => 'boolean'],
			};
		}
		return [
			'name' => $tool, 'operation' => 'settings', 'requires' => [\OCA\Mcp\Modules\Forms\Integration\StructureCapabilities::SETTINGS],
			'description' => $description . ' Requires forms.settings, an inert preview, explicit confirmation and plan_state.',
			'inputSchema' => ['type' => 'object', 'properties' => $properties + FormsSchema::confirmation(),
				'required' => $tool === SettingsInput::STATE ? ['form_id', 'state'] : ['form_id'], 'additionalProperties' => false],
		];
	}
}
