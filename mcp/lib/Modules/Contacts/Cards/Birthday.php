<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;
use Sabre\VObject\Property;

/**
 * The birthday of a card, with or without a year.
 *
 * A birthday without a year is stored the way Apple does it: the placeholder year 1604 plus the X-APPLE-OMIT-YEAR
 * parameter that says it is not a real one. That year is never shown.
 */
final class Birthday {
	/** Placeholder year of a birthday without a year; a leap year, so 29 February is valid. */
	private const NO_YEAR = '1604';

	/** Parameter that names the placeholder year. */
	private const OMIT_YEAR = 'X-APPLE-OMIT-YEAR';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card parsed contact card
	 * @return string YYYY-MM-DD, --MM-DD without a year, the stored text when it is no full date, or '' without a birthday
	 */
	public static function read(VCard $card): string {
		return isset($card->BDAY) ? self::display($card->BDAY) : '';
	}

	/**
	 * @param Property $birthday BDAY property
	 * @return string the date as {@see read()} shows it, without the time a card may carry
	 */
	public static function display(Property $birthday): string {
		$stored = trim((string)$birthday);
		if (preg_match('/^(?:(?<year>\d{4})-?|--)(?<month>\d{2})-?(?<day>\d{2})(?:[T ].*)?$/s', $stored, $date) !== 1) {
			return VisibleText::markControls($stored);
		}
		$year = $date['year'];
		$omitted = isset($birthday[self::OMIT_YEAR]) ? trim((string)$birthday[self::OMIT_YEAR]) : self::NO_YEAR;
		$prefix = $year === '' || $year === self::NO_YEAR || $year === $omitted ? '-' : $year;
		return $prefix . '-' . $date['month'] . '-' . $date['day'];
	}

	/**
	 * Sets or clears the birthday. The date the card already has leaves the property alone, with the time it may carry.
	 *
	 * @param VCard $card card being edited
	 * @param string $date YYYY-MM-DD, --MM-DD or MM-DD, or '' to clear it
	 * @return void
	 * @throws ArgumentValidationException when the text is not a date of the calendar
	 */
	public static function write(VCard $card, string $date): void {
		if ($date === '') {
			$card->remove('BDAY');
			return;
		}
		if (preg_match('/^(?:(?<year>\d{4})-|--)?(?<month>\d{2})-(?<day>\d{2})$/D', $date, $parts) !== 1
			|| !checkdate((int)$parts['month'], (int)$parts['day'], (int)($parts['year'] ?: self::NO_YEAR))) {
			throw new ArgumentValidationException('Invalid argument: birthday', 'birthday',
				Translator::t('a valid date as YYYY-MM-DD, or --MM-DD without the year'));
		}
		$year = $parts['year'] ?: self::NO_YEAR;
		$day = $parts['month'] . '-' . $parts['day'];
		if (self::read($card) === ($year === self::NO_YEAR ? '-' : $year) . '-' . $day) {
			return;
		}
		$birthday = $card->BDAY ?? $card->add('BDAY', '');
		if ($card->getDocumentType() === Document::VCARD40) {
			// vCard 4.0 has only the basic format, and its own way to leave the year out.
			$birthday->setValue(($year === self::NO_YEAR ? '--' : $year) . $parts['month'] . $parts['day']);
			unset($birthday['VALUE'], $birthday[self::OMIT_YEAR]);
			return;
		}
		$birthday->setValue($year . '-' . $day);
		$birthday['VALUE'] = 'DATE';
		if ($year === self::NO_YEAR) {
			$birthday[self::OMIT_YEAR] = self::NO_YEAR;
		} else {
			unset($birthday[self::OMIT_YEAR]);
		}
	}
}
