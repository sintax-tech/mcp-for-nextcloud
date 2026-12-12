<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks;

use DateTimeImmutable;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\ScopedCalendarLookup;
use OCA\Mcp\Access\Visibility\OutputReferenceFilter;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tasks\Composing\TaskData;
use OCA\Mcp\Modules\Tasks\Locating\TaskRowReader;
use OCA\Mcp\Modules\Tasks\Tools\ListTasks;
use OCA\Mcp\Platform\Dav\CalDavDayObjects;
use OCA\Mcp\Platform\MyDay\MyDayTasksRead;

/**
 * Overdue and due-today open tasks for routines_my_day, bounded by calendar and scanned task caps.
 */
final class TasksMyDay implements MyDayTasksRead {
	/** Most visible VTODO calendars inspected in one My Day call. */
	public const MAX_CALENDARS = 10;
	/** Most task objects scanned across calendars in one My Day call. */
	public const MAX_SCANNED = 200;
	/** Most rows loaded across all lists, including unreadable tasks. */
	public const MAX_ROWS = 4 * self::MAX_SCANNED;
	/** Number of objects fetched per chunk from CalDAV storage. */
	private const CHUNK = 100;

	public function __construct(
		private ToolAccess $access,
		private ScopedCalendarLookup $calendars,
		private CalDavDayObjects $store,
		private TaskData $data,
		private TaskRowReader $reader,
		private OutputReferenceFilter $references,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws PolicyUnavailable when the Tasks policy or scope cannot be read now
	 */
	public function due(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array {
		if (!$this->allowed($userId)) {
			return null;
		}
		$this->references->assertAvailable($userId);
		$visible = $this->calendars->visible($userId, 'VTODO');
		$scanLimited = count($visible) > self::MAX_CALENDARS;
		$visible = array_slice($visible, 0, self::MAX_CALENDARS);
		$todayDate = $dayStart->format('Y-m-d');
		$matched = [];
		$overdueCount = 0;
		$todayCount = 0;
		$scanned = 0;
		$rowsRead = 0;

		foreach ($visible as $calendar) {
			$afterId = 0;
			do {
				$batchSize = min(self::CHUNK + 1, self::MAX_SCANNED - $scanned + 1, self::MAX_ROWS - $rowsRead);
				$rows = $this->store->tasks($calendar, $userId, $afterId, $batchSize);
				$rowsRead += count($rows);
				foreach ($rows as $row) {
					$afterId = $row['id'];
					try {
						$parsed = $this->reader->readable($row, $calendar->ownedByOther($userId));
						$item = $this->data->item($parsed);
					} catch (ToolFailure) {
						continue;
					}
					if ($scanned >= self::MAX_SCANNED) {
						$scanLimited = true;
						break 3;
					}
					$scanned++;
					if (in_array($item['status'], ['COMPLETED', 'CANCELLED'], true) || $item['due'] === null) {
						continue;
					}
					$classified = self::classify((string)$item['due'], $todayDate, $dayStart, $dayEnd);
					if ($classified === null) {
						continue;
					}
					if ($classified['bucket'] === 'overdue') {
						$overdueCount++;
					} else {
						$todayCount++;
					}
					$matched[] = [
						'summary' => (string)$item['summary'],
						'due' => (string)$item['due'],
						'allDay' => $classified['allDay'],
						'overdue' => $classified['bucket'] === 'overdue',
						'priority' => (int)$item['priority'],
						'calendarName' => $calendar->name,
						'sortTime' => $classified['sortTime'],
					];
				}
				if ($rowsRead === self::MAX_ROWS) {
					$scanLimited = true;
					break 2;
				}
			} while (count($rows) === $batchSize);
		}

		usort($matched, self::compare(...));
		$kept = array_map(static function (array $row): array {
			unset($row['sortTime']);
			return $row;
		}, array_slice($matched, 0, max(1, $limit)));

		return [
			'overdueCount' => $overdueCount,
			'todayCount' => $todayCount,
			'tasks' => $kept,
			'scannedCount' => $scanned,
			'scanLimited' => $scanLimited,
			'truncated' => count($matched) > max(1, $limit) || $scanLimited,
		];
	}

	/** @throws PolicyUnavailable when the Tasks grant policy cannot be read now */
	private function allowed(string $userId): bool {
		try {
			return $this->access->allowed(ListTasks::definition()->toArray(), $userId);
		} catch (GrantUnknown) {
			return false;
		}
	}

	/**
	 * @return array{bucket:'overdue'|'today', allDay:bool, sortTime:int}|null
	 */
	private static function classify(string $due, string $todayDate, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd): ?array {
		if (strlen($due) === 10 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1) {
			if ($due < $todayDate) {
				$dt = DateTimeImmutable::createFromFormat('!Y-m-d', $due, $dayStart->getTimezone());
				return ['bucket' => 'overdue', 'allDay' => true, 'sortTime' => $dt !== false ? $dt->getTimestamp() : 0];
			}
			if ($due === $todayDate) {
				return ['bucket' => 'today', 'allDay' => true, 'sortTime' => $dayEnd->getTimestamp()];
			}
			return null;
		}
		try {
			$dt = new DateTimeImmutable($due);
		} catch (\Exception) {
			return null;
		}
		if ($dt < $dayStart) {
			return ['bucket' => 'overdue', 'allDay' => false, 'sortTime' => $dt->getTimestamp()];
		}
		if ($dt < $dayEnd) {
			return ['bucket' => 'today', 'allDay' => false, 'sortTime' => $dt->getTimestamp()];
		}
		return null;
	}

	/**
	 * Overdue tasks first (oldest due first), then timed tasks due today, then date-only tasks due today.
	 *
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function compare(array $a, array $b): int {
		if ($a['overdue'] !== $b['overdue']) {
			return $a['overdue'] ? -1 : 1;
		}
		if (!$a['overdue'] && $a['allDay'] !== $b['allDay']) {
			return $a['allDay'] ? 1 : -1;
		}
		$byTime = $a['sortTime'] <=> $b['sortTime'];
		if ($byTime !== 0) {
			return $byTime;
		}
		$pa = $a['priority'] === 0 ? 10 : $a['priority'];
		$pb = $b['priority'] === 0 ? 10 : $b['priority'];
		if ($pa !== $pb) {
			return $pa <=> $pb;
		}
		return strcmp((string)$a['summary'], (string)$b['summary']);
	}
}
