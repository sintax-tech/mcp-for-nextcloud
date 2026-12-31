<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Says the typed fields of a contact plan as a person reads them: e-mails, phones, addresses, birthday and name parts. */
final class ContactEntryText {
	/** @var array<string, string> card key that holds the types of every plain list */
	private const DETAILS = ['emails' => 'email_details', 'phones' => 'phone_details'];

	/** Longest text of one field. */
	private const MAX = 300;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Whether this class renders a field; the others are plain texts.
	 *
	 * @param string $field key of a contact field
	 * @return bool whether {@see text()} knows it
	 */
	public static function handles(string $field): bool {
		return isset(self::DETAILS[$field]) || in_array($field, ['addresses', 'birthday', 'structured_name'], true);
	}

	/**
	 * What the field stores, to tell a change that two equal texts would hide.
	 *
	 * @param string $field key of a contact field
	 * @param array<string, mixed> $card card of the plan
	 * @return mixed the value with its types, preferred mark and label
	 */
	public static function stored(string $field, array $card): mixed {
		return [$card[$field] ?? null, $card[self::DETAILS[$field] ?? ''] ?? null];
	}

	/**
	 * @param string $field key of a contact field
	 * @param array<string, mixed> $card card of the plan
	 * @return string|null inert Markdown on one line, or null when the field is empty
	 */
	public static function text(string $field, array $card): ?string {
		$value = $card[$field] ?? null;
		$text = match ($field) {
			'emails', 'phones' => is_array($card[self::DETAILS[$field]] ?? null)
				? self::entries($card[self::DETAILS[$field]], static fn (array $entry): string => self::scalar($entry['value'] ?? ''))
				: implode(', ', array_filter(array_map(self::scalar(...), is_array($value) ? $value : []), static fn (string $item): bool => $item !== '')),
			'addresses' => self::entries(is_array($value) ? $value : [], self::address(...)),
			'birthday' => self::birthday(self::scalar($value)),
			'structured_name' => self::name(is_array($value) ? $value : []),
			default => '',
		};
		return $text === '' ? null : PlanText::inline($text, self::MAX);
	}

	/**
	 * @param array<mixed> $entries entries of the card
	 * @param callable(array<string, mixed>): string $value readable value of one entry
	 * @return string the entries, each with its qualifiers in parentheses
	 */
	private static function entries(array $entries, callable $value): string {
		$texts = [];
		foreach ($entries as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$qualifiers = array_map(self::type(...), array_map(self::scalar(...), (array)($entry['types'] ?? [])));
			if (($entry['preferred'] ?? false) === true) {
				$qualifiers[] = Translator::t('preferred');
			}
			if (self::scalar($entry['label'] ?? '') !== '') {
				$qualifiers[] = '"' . self::scalar($entry['label']) . '"';
			}
			$texts[] = $value($entry) . ($qualifiers === [] ? '' : ' (' . implode(', ', $qualifiers) . ')');
		}
		return implode('; ', $texts);
	}

	/**
	 * @param array<string, mixed> $address address of the card
	 * @return string its parts in the order an envelope has them
	 */
	private static function address(array $address): string {
		$part = static fn (string $name): string => self::scalar($address[$name] ?? '');
		return implode(', ', array_filter([$part('street'), $part('extended'), trim($part('postcode') . ' ' . $part('city')),
			$part('region'), $part('country'), $part('pobox') === '' ? '' : Translator::t('P.O. box %s', [$part('pobox')])],
			static fn (string $text): bool => $text !== ''));
	}

	/**
	 * @param string $date birthday of the card
	 * @return string the date, saying when the year is unknown
	 */
	private static function birthday(string $date): string {
		return str_starts_with($date, '--') ? Translator::t('%s (month-day, without the year)', [substr($date, 2)]) : $date;
	}

	/**
	 * @param array<string, mixed> $name name parts of the card
	 * @return string every filled part with its label, because their order differs between languages
	 */
	private static function name(array $name): string {
		$labels = [
			'prefix' => Translator::t('prefix'),
			'given' => Translator::t('first name'),
			'additional' => Translator::t('middle names'),
			'family' => Translator::t('last name'),
			'suffix' => Translator::t('suffix'),
		];
		$parts = [];
		foreach ($labels as $part => $label) {
			if (self::scalar($name[$part] ?? '') !== '') {
				$parts[] = $label . ' ' . self::scalar($name[$part]);
			}
		}
		return implode(', ', $parts);
	}

	/**
	 * @param string $type lower-case vCard type
	 * @return string the word a person uses for the common ones, the type itself otherwise
	 */
	private static function type(string $type): string {
		return match ($type) {
			'home' => Translator::t('personal'),
			'work' => Translator::t('work'),
			'cell' => Translator::t('mobile'),
			'other' => Translator::t('other'),
			default => $type,
		};
	}

	/**
	 * @param mixed $value raw plan value
	 * @return string the trimmed text of a scalar, empty otherwise
	 */
	private static function scalar(mixed $value): string {
		return is_scalar($value) ? trim((string)$value) : '';
	}
}
