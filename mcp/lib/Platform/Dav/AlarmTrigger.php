<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;
use Sabre\VObject\Component\VAlarm;
use Sabre\VObject\DateTimeParser;
use Throwable;
/** Reads unambiguous native alarm triggers without repairing foreign data. */
final class AlarmTrigger {
	/**
	 * @param VAlarm $alarm component with a relative trigger
	 * @return int|null signed seconds, or null for absolute/invalid/ambiguous data
	 */
	public static function offset(VAlarm $alarm): ?int {
		if (count($alarm->select('TRIGGER')) !== 1 || $alarm->TRIGGER->getValueType() !== 'DURATION' || self::parameter($alarm, 'VALUE', 'DURATION') !== 'DURATION') {
			return null;
		}
		$value = (string)$alarm->TRIGGER;
		// Sabre's duration parser is permissive; do not discard malformed components it might repair.
		if (!preg_match('/^[+-]?P(?:[0-9]+W|(?:[0-9]+D(?:T(?:[0-9]+H(?:[0-9]+M)?(?:[0-9]+S)?|[0-9]+M(?:[0-9]+S)?|[0-9]+S))?|T(?:[0-9]+H(?:[0-9]+M)?(?:[0-9]+S)?|[0-9]+M(?:[0-9]+S)?|[0-9]+S)))$/D', $value)) {
			return null;
		}
		try {
			$d = DateTimeParser::parseDuration($value);
			$seconds = $d->d * 86400 + $d->h * 3600 + $d->i * 60 + $d->s;
			return is_int($seconds) ? ($d->invert ? -$seconds : $seconds) : null;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * @param VAlarm $alarm inspected component
	 * @param string $name trigger parameter
	 * @param string $default missing parameter value
	 * @return string unambiguous enum, or empty string
	 */
	public static function parameter(VAlarm $alarm, string $name, string $default): string {
		$matches = [];
		foreach ($alarm->TRIGGER?->parameters() ?? [] as $parameter) {
			if ($parameter->name === $name) {
				$matches = array_merge($matches, $parameter->getParts());
			}
		}
		return $matches === [] ? $default : (count($matches) === 1 ? strtoupper($matches[0]) : '');
	}

	/**
	 * @param VAlarm $alarm Native alarm, including foreign or malformed data.
	 * @param int $index Position after serialization and reparsing.
	 * @return array<string,mixed> Safe projection shared by Calendar and Tasks.
	 */
	public static function projection(VAlarm $alarm, int $index): array {
		return [
			'index' => $index, 'action' => (string)($alarm->ACTION ?? ''),
			'related' => self::parameter($alarm, 'RELATED', 'START'),
			'trigger' => (string)($alarm->TRIGGER ?? ''),
			'offsetSeconds' => self::offset($alarm),
			'description' => (string)($alarm->DESCRIPTION ?? ''),
			'repeat' => (string)($alarm->REPEAT ?? ''),
		];
	}
}
