<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;

/**
 * Reads a typed recurrence id key back into its value (UI-SC): 'date:YYYYMMDD' or 'instant:YYYYMMDDTHHMMSSZ' in UTC,
 * exactly as OccurrenceRecurrenceId::key() writes it. One parser for the owner's request and the owner's list.
 */
final class RecurrenceKey {
	/**
	 * @param string $value typed key
	 * @return OccurrenceRecurrenceId the same recurrence id
	 * @throws InvalidArgumentException unless the value is a valid DATE or UTC DATE-TIME key
	 */
	public static function parse(string $value): OccurrenceRecurrenceId {
		if (preg_match('/^date:([0-9]{8})$/D', $value, $m) === 1) {
			return OccurrenceRecurrenceId::date($m[1]);
		}
		if (preg_match('/^instant:([0-9]{8}T[0-9]{6}Z)$/D', $value, $m) === 1) {
			$instant = DateTimeImmutable::createFromFormat('!Ymd\\THis\\Z', $m[1], new DateTimeZone('UTC'));
			if ($instant !== false && $instant->format('Ymd\\THis\\Z') === $m[1]) {
				return OccurrenceRecurrenceId::instant($instant);
			}
		}
		throw new InvalidArgumentException('Invalid request');
	}
}
