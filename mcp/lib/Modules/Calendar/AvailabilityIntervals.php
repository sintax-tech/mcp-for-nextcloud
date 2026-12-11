<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

/** Half-open UTC intervals for personal and native availability. */
final class AvailabilityIntervals {
	/** Static interval operations only. */
	private function __construct() {}

	/** @param array{int,int} $left First range. @param array{int,int} $right Second range. @return array{int,int}|null Overlap. */
	public static function overlap(array $left, array $right): ?array {
		$start = max($left[0], $right[0]);
		$end = min($left[1], $right[1]);
		return $start < $end ? [$start, $end] : null;
	}

	/** @param list<array{int,int}> $intervals Positive ranges. @return list<array{int,int}> Sorted, disjoint union. */
	public static function merge(array $intervals): array {
		sort($intervals);
		$merged = [];
		foreach ($intervals as [$start, $end]) {
			$last = array_key_last($merged);
			if ($last !== null && $start <= $merged[$last][1]) {
				$merged[$last][1] = max($end, $merged[$last][1]);
			} else {
				$merged[] = [$start, $end];
			}
		}
		return $merged;
	}

	/** @param array{int,int} $range Range to cut. @param list<array{int,int}> $cuts Sorted, merged ranges. @return list<array{int,int}> Remainder. */
	public static function subtract(array $range, array $cuts): array {
		$parts = [];
		[$start, $end] = $range;
		foreach ($cuts as $cut) {
			$overlap = self::overlap([$start, $end], $cut);
			if ($overlap === null) continue;
			if ($start < $overlap[0]) $parts[] = [$start, $overlap[0]];
			$start = $overlap[1];
			if ($start === $end) break;
		}
		if ($start < $end) $parts[] = [$start, $end];
		return $parts;
	}

	/** @param array{int,int} $range UTC range. @return array{start:string,end:string} Wire-format timestamps. */
	public static function iso(array $range): array {
		return ['start' => gmdate('Y-m-d\TH:i:s\Z', $range[0]), 'end' => gmdate('Y-m-d\TH:i:s\Z', $range[1])];
	}
}
