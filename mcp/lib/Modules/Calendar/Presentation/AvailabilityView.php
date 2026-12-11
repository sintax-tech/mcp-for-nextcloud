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
 * One bounded page of checked windows for the chat view, with optional actor-only participation details.
 *
 * @phpstan-type Slot array{start:string,end:string,localStart:string,localEnd:string,status:'free'|'busy'|'unknown'}
 * @phpstan-type Navigation array{days:1|7|null,previous:?array{start:string,end:string},next:?array{start:string,end:string},today?:?array{start:string,end:string}}
 */
final class AvailabilityView {
	/** Static projection of existing read results. */
	private function __construct() {}

	private const RESULT_KEY = 'calendarAvailability';

	/** @return ToolUi chat association for the two free/busy reads */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::AVAILABILITY_URI, ['model', 'app'], resultKey: self::RESULT_KEY);
	}

	/**
	 * @param DateTimeImmutable $start inclusive start
	 * @param DateTimeImmutable $end exclusive end
	 * @param list<array{participant:string, status:string}> $rows existing privacy-filtered verdicts
	 * @param DateTimeZone $zone the explicitly requested display zone
	 * @return Slot net availability without account or event details
	 */
	public static function slot(DateTimeImmutable $start, DateTimeImmutable $end, array $rows, DateTimeZone $zone): array {
		$statuses = array_column($rows, 'status');
		$status = match (true) {
			in_array('busy', $statuses, true) => 'busy',
			array_unique($statuses) === ['free'] => 'free',
			default => 'unknown',
		};
		return [
			'start' => self::utc($start),
			'end' => self::utc($end),
			'localStart' => $start->setTimezone($zone)->format(DATE_ATOM),
			'localEnd' => $end->setTimezone($zone)->format(DATE_ATOM),
			'status' => $status,
		];
	}

	/**
	 * @param array<string, mixed> $fallback aggregate text response data
	 * @param DateTimeImmutable $start start of the check or search horizon
	 * @param DateTimeImmutable $end end of that same window
	 * @param DateTimeZone $zone the explicitly requested display zone
	 * @param list<Slot> $slots checked windows only
	 * @param bool $actorIncluded whether the authenticated account was among the checked participants
	 * @param bool $suggest whether the view is a suggestion search with working hours
	 * @param int|null $nextIndex continuation within the same search, if available
	 * @param array<string,mixed> $personal Personal busy ranges, informational events and native conflicts, when admitted.
	 * @return array<string, mixed> text fallback and chat view data
	 */
	public static function result(array $fallback, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $zone, array $slots, bool $actorIncluded, bool $suggest = false, ?int $nextIndex = null, array $personal = []): array {
		$start = $start->setTimezone($zone);
		$end = $end->setTimezone($zone);
		$oneDay = $start->format('Y-m-d') === $end->setTimestamp($end->getTimestamp() - 1)->format('Y-m-d');
		$navigation = $suggest && !$oneDay ? self::searchNavigation($start, $end) : self::dayNavigation($start, $end, $suggest);
		$navigation['today'] = self::today($start, $end, $suggest);
		return ToolResult::json($fallback + $personal) + ['structuredContent' => [self::RESULT_KEY => [
			'mode' => $suggest ? 'suggest' : 'check',
			'timezone' => $zone->getName(),
			'start' => self::utc($start),
			'end' => self::utc($end),
			'slots' => $slots,
			'actorIncluded' => $actorIncluded,
			'navigation' => $navigation,
			'nextIndex' => $nextIndex,
		] + $personal]];
	}

	/**
	 * @param DateTimeImmutable $start start in the display zone
	 * @param DateTimeImmutable $end end in the display zone
	 * @param bool $suggest whether to keep the civil search span
	 * @return Navigation neighboring local dates at the same local start
	 */
	private static function dayNavigation(DateTimeImmutable $start, DateTimeImmutable $end, bool $suggest): array {
		$previous = $start->modify('-1 day');
		// Moving back onto a skipped date can normalize to the starting date.
		if ($previous == $start) $previous = $start->modify('-2 days');
		$next = $start->modify('+1 day');
		return [
			'days' => 1,
			'previous' => self::shifted($start, $end, $previous, $suggest),
			'next' => self::shifted($start, $end, $next, $suggest),
		];
	}

	/**
	 * @param DateTimeImmutable $start inclusive horizon start in the display zone
	 * @param DateTimeImmutable $end exclusive horizon end in the display zone
	 * @return Navigation adjacent search horizons keeping the civil length, within the tool's bounds
	 */
	private static function searchNavigation(DateTimeImmutable $start, DateTimeImmutable $end): array {
		$elapsed = $end->getTimestamp() - $start->getTimestamp();
		$civil = $elapsed + $end->getOffset() - $start->getOffset();
		$length = $civil > 0 ? $civil : $elapsed;
		$previous = $start->modify("-$length seconds");
		$next = $end->modify("+$length seconds");
		// If the new endpoint falls in a clock gap and normalizes across its anchor, keep a positive elapsed interval.
		if ($previous >= $start) $previous = $start->setTimestamp($start->getTimestamp() - $elapsed);
		if ($next <= $end) $next = $end->setTimestamp($end->getTimestamp() + $elapsed);
		$previous = max($previous, $start->modify('-7 days'), $start->setTimestamp($start->getTimestamp() - 8 * 86400));
		$next = min($next, $end->modify('+7 days'), $end->setTimestamp($end->getTimestamp() + 8 * 86400));
		return [
			'days' => match ($civil) { 86400 => 1, 7 * 86400 => 7, default => null },
			'previous' => $start <= $previous->modify('+7 days') ? self::range($previous, $start) : null,
			'next' => self::range($end, $next),
		];
	}

	/**
	 * @param DateTimeImmutable $start horizon start in the display timezone
	 * @param DateTimeImmutable $end horizon end in the same timezone
	 * @param bool $suggest whether the horizon uses civil time
	 * @return array{start:string,end:string}|null equivalent window starting today in that timezone
	 */
	private static function today(DateTimeImmutable $start, DateTimeImmutable $end, bool $suggest): ?array {
		$today = new DateTimeImmutable('today', $start->getTimezone());
		if ($today->format('Y-m-d') === $start->format('Y-m-d')) {
			return self::range($start, $end);
		}
		$from = $start->setDate((int)$today->format('Y'), (int)$today->format('n'), (int)$today->format('j'));
		return self::shifted($start, $end, $from, $suggest);
	}

	/**
	 * @param DateTimeImmutable $start current horizon start
	 * @param DateTimeImmutable $end current horizon end
	 * @param DateTimeImmutable $from new start in the display timezone
	 * @param bool $suggest whether the horizon uses civil time
	 * @return array{start:string,end:string}|null translated horizon within the read's bounds
	 */
	private static function shifted(DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $from, bool $suggest): ?array {
		$duration = $end->getTimestamp() - $start->getTimestamp();
		$civil = $duration + $end->getOffset() - $start->getOffset();
		$to = $suggest && $civil > 0 ? $from->modify("+$civil seconds") : $from->setTimestamp($from->getTimestamp() + $duration);
		if ($suggest && ($to > $from->modify('+7 days') || $to->getTimestamp() - $from->getTimestamp() > 8 * 86400)) {
			return null;
		}
		return self::range($from, $to);
	}

	/**
	 * @param DateTimeImmutable $from inclusive start
	 * @param DateTimeImmutable $to exclusive end
	 * @return array{start:string,end:string}|null positive UTC range when both endpoints fit the tool's date syntax
	 */
	private static function range(DateTimeImmutable $from, DateTimeImmutable $to): ?array {
		$range = ['start' => self::utc($from), 'end' => self::utc($to)];
		return $from < $to && strlen($range['start']) === 20 && strlen($range['end']) === 20 ? $range : null;
	}

	/**
	 * @param DateTimeImmutable $instant exact instant in any parsed timezone
	 * @return string ISO timestamp with seconds and Z
	 */
	private static function utc(DateTimeImmutable $instant): string {
		return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
	}
}
