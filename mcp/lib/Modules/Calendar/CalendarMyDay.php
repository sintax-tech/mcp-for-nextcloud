<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Calendar\Reading\ListEventsHandler;
use OCA\Mcp\Modules\Calendar\Tools\ListEvents;
use OCA\Mcp\Platform\MyDay\MyDayCalendarRead;

/**
 * Today's visible calendar events for routines_my_day, reusing calendar_list_events and its AV-1 projection.
 */
final class CalendarMyDay implements MyDayCalendarRead {
	public function __construct(
		private ToolAccess $access,
		private ListEventsHandler $events,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws PolicyUnavailable when the Calendar policy or scope cannot be read now
	 */
	public function today(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array {
		if (!$this->allowed($userId)) {
			return null;
		}
		$result = $this->events->handle($userId, [
			'from' => $dayStart->format(DATE_ATOM),
			'to' => $dayEnd->format(DATE_ATOM),
		], true);
		if (($result['isError'] ?? false) === true) {
			return null;
		}
		[$rows, $sourceTruncated] = $this->extractRows($result);
		usort($rows, self::compare(...));
		$projected = array_map(self::project(...), array_slice($rows, 0, max(1, $limit)));
		return [
			'count' => count($rows),
			'events' => $projected,
			'truncated' => count($rows) > max(1, $limit) || $sourceTruncated,
		];
	}

	/** @throws PolicyUnavailable when the Calendar grant policy cannot be read now */
	private function allowed(string $userId): bool {
		try {
			return $this->access->allowed(ListEvents::definition()->toArray(), $userId);
		} catch (GrantUnknown) {
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $result MCP result from ListEventsHandler
	 * @return array{0: list<array<string, mixed>>, 1: bool} rows and whether the source listing truncated
	 */
	private function extractRows(array $result): array {
		$agenda = $result['structuredContent']['agenda'] ?? null;
		if (is_array($agenda) && isset($agenda['events']) && is_array($agenda['events'])) {
			return [
				array_values(array_filter($agenda['events'], is_array(...))),
				($agenda['truncated'] ?? false) === true,
			];
		}
		$decoded = json_decode((string)($result['content'][0]['text'] ?? ''), true);
		if (!is_array($decoded)) {
			return [[], false];
		}
		$items = isset($decoded['items']) && is_array($decoded['items']) ? $decoded['items'] : $decoded;
		return [
			array_values(array_filter($items, is_array(...))),
			($decoded['truncated'] ?? false) === true,
		];
	}

	/**
	 * @param array<string, mixed> $row one event row from AgendaView or EventMapper
	 * @return array<string, mixed> minimal safe projection for My Day
	 */
	private static function project(array $row): array {
		$redacted = ($row['redacted'] ?? false) === true;
		$item = [
			'start' => (string)($row['start'] ?? ''),
			'end' => (string)($row['end'] ?? ''),
			'allDay' => ($row['allDay'] ?? false) === true,
			'calendarName' => (string)($row['calendarName'] ?? ''),
			'color' => isset($row['color']) && is_string($row['color']) ? $row['color'] : null,
			'availability' => (string)($row['availability'] ?? 'busy'),
			'redacted' => $redacted,
		];
		if ($redacted) {
			return $item;
		}
		return $item + [
			'summary' => (string)($row['summary'] ?? ''),
			'informative' => ($row['informative'] ?? false) === true,
			'participates' => ($row['participates'] ?? false) === true,
		];
	}

	/**
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function compare(array $a, array $b): int {
		$aAllDay = ($a['allDay'] ?? false) === true;
		$bAllDay = ($b['allDay'] ?? false) === true;
		if ($aAllDay !== $bAllDay) {
			return $aAllDay ? -1 : 1;
		}
		$byStart = self::timestamp((string)($a['start'] ?? '')) <=> self::timestamp((string)($b['start'] ?? ''));
		if ($byStart !== 0) {
			return $byStart;
		}
		return strcmp((string)($a['summary'] ?? ''), (string)($b['summary'] ?? ''));
	}

	private static function timestamp(string $value): int {
		try {
			return (new DateTimeImmutable($value))->getTimestamp();
		} catch (\Exception) {
			return 0;
		}
	}
}
