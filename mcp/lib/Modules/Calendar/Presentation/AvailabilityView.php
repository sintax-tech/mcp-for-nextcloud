<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/**
 * One bounded page of checked windows for the chat view. The payload carries
 * aggregate verdicts and dates only. The original JSON text stays intact.
 *
 * @phpstan-type Slot array{start:string,end:string,status:'free'|'busy'|'unknown'}
 */
final class AvailabilityView {
	/** Static projection of existing read results. */
	private function __construct() {}

	/** @return ToolUi chat association for the two free/busy reads */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::AVAILABILITY_URI, ['model', 'app']);
	}

	/**
	 * @param DateTimeImmutable $start inclusive start
	 * @param DateTimeImmutable $end exclusive end
	 * @param list<array{participant:string, status:string}> $rows existing privacy-filtered verdicts
	 * @return Slot net availability without account or event details
	 */
	public static function slot(DateTimeImmutable $start, DateTimeImmutable $end, array $rows): array {
		$statuses = array_column($rows, 'status');
		$status = match (true) {
			in_array('busy', $statuses, true) => 'busy',
			array_unique($statuses) === ['free'] => 'free',
			default => 'unknown',
		};
		return ['start' => self::utc($start), 'end' => self::utc($end), 'status' => $status];
	}

	/**
	 * @param array<string, mixed> $fallback unchanged text response data
	 * @param DateTimeImmutable $start start of the check or search horizon
	 * @param DateTimeImmutable $end end of that same window
	 * @param DateTimeZone $zone the explicitly requested display zone
	 * @param list<Slot> $slots checked windows only
	 * @param bool $actorIncluded whether the authenticated account was among the checked participants
	 * @param bool $suggest whether the view is a suggestion search with working hours
	 * @param int|null $nextIndex continuation within the same search, if available
	 * @return array<string, mixed> text fallback and chat view data
	 */
	public static function result(array $fallback, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $zone, array $slots, bool $actorIncluded, bool $suggest = false, ?int $nextIndex = null): array {
		$start = $start->setTimezone($zone);
		$end = $end->setTimezone($zone);
		$days = $suggest && $end >= $start->modify('+7 days') ? 7 : 1;
		return ToolResult::json($fallback) + ['structuredContent' => ['calendarAvailability' => [
			'mode' => $suggest ? 'suggest' : 'check',
			'timezone' => $zone->getName(),
			'start' => self::utc($start),
			'end' => self::utc($end),
			'slots' => $slots,
			'actorIncluded' => $actorIncluded,
			'navigation' => [
				'days' => $days,
				'previous' => self::shift($start, $end, -$days, $suggest),
				'next' => self::shift($start, $end, $days, $suggest),
			],
			'nextIndex' => $nextIndex,
		]]];
	}

	/**
	 * @param DateTimeImmutable $start start in the display zone
	 * @param DateTimeImmutable $end end in the display zone
	 * @param int $days number of local calendar days to move
	 * @param bool $suggest preserve local horizon endpoints for suggestions when possible
	 * @return array{start:string,end:string}|null next bounded UTC range, when representable by the tool
	 */
	private static function shift(DateTimeImmutable $start, DateTimeImmutable $end, int $days, bool $suggest): ?array {
		$offset = sprintf('%+d days', $days);
		$from = $start->modify($offset);
		if ($from == $start) {
			// A date-line jump can skip an entire local date.
			$offset = sprintf('%+d days', $days * 2);
			$from = $start->modify($offset);
		}
		$elapsed = $end->getTimestamp() - $start->getTimestamp();
		$to = $suggest ? $end->modify($offset) : $from->setTimestamp($from->getTimestamp() + $elapsed);
		if ($to <= $from) {
			// A skipped wall-clock time can normalize past the original local end.
			$to = $from->setTimestamp($from->getTimestamp() + $elapsed);
		}
		if ($suggest) {
			$to = min($to, $from->modify('+7 days'), $from->setTimestamp($from->getTimestamp() + 8 * 86400));
		}
		$range = ['start' => self::utc($from), 'end' => self::utc($to)];
		return strlen($range['start']) === 20 && strlen($range['end']) === 20 ? $range : null;
	}

	/**
	 * @param DateTimeImmutable $instant exact instant in any parsed timezone
	 * @return string ISO timestamp with seconds and Z
	 */
	private static function utc(DateTimeImmutable $instant): string {
		return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
	}
}
