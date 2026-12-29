<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Settings;

use OCA\Mcp\Modules\Forms\Editing\EditValues;

/** Defines the closed native PATCH parameters and converts explicitly zoned dates. */
final class SettingsInput {
	public const CONFIGURE = 'forms_configure';
	public const STATE = 'forms_set_state';
	public const EMAIL = 'forms_set_confirmation_email';
	public const STATE_NAMES = [0 => 'active', 1 => 'closed', 2 => 'archived'];
	public const STATES = ['open' => 0, 'close' => 1, 'archive' => 2, 'reactivate' => 1];
	public const FIELDS = [
		'title' => 'title', 'description' => 'description', 'submission_message' => 'submissionMessage',
		'opens' => 'opens', 'expires' => 'expires', 'show_expiration' => 'showExpiration',
		'max_submissions' => 'maxSubmissions', 'submit_multiple' => 'submitMultiple',
		'allow_edit_submissions' => 'allowEditSubmissions',
		'enabled' => 'confirmationEmailEnabled', 'recipient_question_id' => 'confirmationEmailQuestionId',
		'subject' => 'confirmationEmailSubject', 'body' => 'confirmationEmailBody',
	];
	public const TEXT_LIMITS = ['title' => 256, 'description' => 8192, 'submission_message' => 2048, 'subject' => 255, 'body' => 8192];
	public const CONFIG_FIELDS = ['title', 'description', 'submission_message', 'opens', 'expires', 'show_expiration',
		'max_submissions', 'submit_multiple', 'allow_edit_submissions'];
	public const EMAIL_FIELDS = ['enabled', 'recipient_question_id', 'subject', 'body'];

	/** @return list<string> native field selectors for one tool */
	public static function fields(string $tool): array {
		return match ($tool) {
			self::CONFIGURE => self::CONFIG_FIELDS,
			self::EMAIL => self::EMAIL_FIELDS,
			self::STATE => ['state'],
		};
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @return array<string,mixed> canonical native patch with only the requested fields
	 */
	public static function patch(string $tool, array $arguments): array {
		$patch = [];
		foreach (self::fields($tool) as $key) {
			if (!array_key_exists($key, $arguments)) {
				continue;
			}
			$value = $arguments[$key];
			$native = self::FIELDS[$key] ?? $key;
			$patch[$native] = match ($key) {
				'opens', 'expires' => self::timestamp($value, $key),
				'state' => is_string($value) ? (self::STATES[$value] ?? EditValues::invalid($key)) : EditValues::invalid($key),
				'subject' => self::subject($value),
				'title', 'description', 'submission_message', 'body' => EditValues::text($value, $key === 'title' ? 1 : 0, self::TEXT_LIMITS[$key], $key),
				default => $value,
			};
		}
		if ($patch === []) {
			EditValues::invalid('settings');
		}
		return EditValues::canonical($patch);
	}

	/** @return string Valid one-line confirmation email subject. */
	private static function subject(mixed $value): string {
		$text = EditValues::text($value, 0, self::TEXT_LIMITS['subject'], 'subject');
		if (strpbrk($text, "\r\n") !== false) {
			EditValues::invalid('subject');
		}
		return $text;
	}

	/** @return int Unix seconds, or the native 0 sentinel when clearing a date */
	private static function timestamp(mixed $value, string $key): int {
		if ($value === null) {
			return 0;
		}
		if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/', $value) !== 1) {
			EditValues::invalid($key);
		}
		$normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1) . '+00:00' : $value;
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
		if ($date === false || $date->format('Y-m-d\TH:i:sP') !== $normalized || $date->getTimestamp() <= 0
			|| ($key === 'expires' && $date->getTimestamp() > 2147483647)) {
			EditValues::invalid($key);
		}
		return $date->getTimestamp();
	}
}
