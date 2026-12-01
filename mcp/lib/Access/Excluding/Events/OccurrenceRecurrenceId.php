<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Canonical typed original occurrence: a civil DATE or a second-precision absolute DATE-TIME. */
final readonly class OccurrenceRecurrenceId {
	/** @param string $type validated date or instant @param string $value canonical internal value */
	private function __construct(private string $type, private string $value) {}

	/**
	 * @param string $value exact valid iCalendar basic-format civil date, without timezone conversion
	 * @return self typed DATE identity
	 * @throws InvalidArgumentException when the date is malformed or normalizes to another day
	 */
	public static function date(string $value): self {
		$date = DateTimeImmutable::createFromFormat('!Ymd', $value, new DateTimeZone('UTC'));
		$errors = DateTimeImmutable::getLastErrors();
		if (preg_match('/^[0-9]{8}$/D', $value) !== 1 || $date === false || $date->format('Ymd') !== $value
			|| ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
			throw new InvalidArgumentException('Invalid recurrence date');
		}
		return new self('date', $value);
	}

	/**
	 * @param DateTimeImmutable $value original DTSTART instant resolved by the native property parser
	 * @return self DATE-TIME identity independent of its source TZID or UTC offset
	 * @throws InvalidArgumentException when fractional seconds would lose identity precision
	 */
	public static function instant(DateTimeImmutable $value): self {
		if ($value->format('u') !== '000000') throw new InvalidArgumentException('Invalid recurrence instant');
		return new self('instant', $value->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'));
	}

	/** @return string date or instant discriminator for the strict internal persistence codec */
	public function type(): string { return $this->type; }

	/** @return string canonical internal RID payload, never an administrative display field */
	public function value(): string { return $this->value; }

	/** @return string internal typed value, never an administrative reference or display field */
	public function key(): string { return $this->type . ':' . $this->value; }
}
