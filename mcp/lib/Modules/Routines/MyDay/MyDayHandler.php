<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\MyDay;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Routines\Presentation\MyDaySchema;
use OCA\Mcp\Platform\MyDay\MyDaySources;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Aggregates today's calendar, due tasks, cached unread mail and unread Talk conversations into one bounded,
 * read-only summary. Each block runs only when its module port is bound and permits the actor.
 */
final class MyDayHandler {
	public const MAX_EVENTS = 8;
	public const MAX_TASKS = 8;
	public const MAX_MAIL = 3;
	public const MAX_TALK = 5;

	public function __construct(
		private MyDaySources $sources,
		private UserTimezone $zones,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param bool $chatApps whether to attach the chat card view in structuredContent
	 * @return array{content: list<array{type:string, text:string}>, structuredContent?: array<string, mixed>}
	 * @throws PolicyUnavailable when the policy store cannot be read
	 */
	public function handle(string $userId, bool $chatApps = false): array {
		$zone = $this->resolveZone($userId);
		$now = $this->time->now()->setTimezone($zone);
		$dayStart = $now->setTime(0, 0);
		$dayEnd = $dayStart->modify('+1 day')->setTime(0, 0);

		$payload = [
			'date' => $dayStart->format('Y-m-d'),
			'timeZone' => $zone->getName(),
			'untrustedContent' => true,
			'calendar' => $this->calendarBlock($userId, $dayStart, $dayEnd),
			'tasks' => $this->tasksBlock($userId, $dayStart, $dayEnd),
			'mail' => $this->mailBlock($userId, $zone),
			'talk' => $this->talkBlock($userId),
		];

		$result = ToolResult::json($payload);
		if (!$chatApps) {
			return $result;
		}
		return $result + ['structuredContent' => [MyDaySchema::VIEW_KEY => MyDayView::project($payload)]];
	}

	private function resolveZone(string $userId): DateTimeZone {
		try {
			return $this->zones->forUser($userId);
		} catch (Throwable) {
			return new DateTimeZone('UTC');
		}
	}

	/** @return array<string, mixed> */
	private function calendarBlock(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd): array {
		$port = $this->sources->calendar();
		if ($port === null) {
			return ['available' => false];
		}
		$raw = $this->safeRead('calendar', static fn (): ?array => $port->today($userId, $dayStart, $dayEnd, self::MAX_EVENTS));
		if ($raw === null) {
			return ['available' => false];
		}
		$events = [];
		foreach (array_slice((array)($raw['events'] ?? []), 0, self::MAX_EVENTS) as $row) {
			if (!is_array($row)) {
				continue;
			}
			$redacted = ($row['redacted'] ?? false) === true;
			$item = [
				'start' => (string)($row['start'] ?? ''),
				'end' => (string)($row['end'] ?? ''),
				'allDay' => ($row['allDay'] ?? false) === true,
				'calendarName' => MyDaySanitizer::text((string)($row['calendarName'] ?? ''), MyDaySanitizer::MAX_NAME),
				'color' => MyDaySanitizer::color(isset($row['color']) && is_string($row['color']) ? $row['color'] : null),
				'availability' => (string)($row['availability'] ?? 'busy'),
				'redacted' => $redacted,
			];
			if (!$redacted) {
				$item['summary'] = MyDaySanitizer::text((string)($row['summary'] ?? ''), MyDaySanitizer::MAX_TITLE);
				$item['informative'] = ($row['informative'] ?? false) === true;
				$item['participates'] = ($row['participates'] ?? false) === true;
			}
			$events[] = $item;
		}
		return [
			'available' => true,
			'count' => (int)($raw['count'] ?? count($events)),
			'scanLimited' => ($raw['scanLimited'] ?? $raw['truncated'] ?? false) === true,
			'events' => $events,
			'truncated' => ($raw['truncated'] ?? false) === true,
		];
	}

	/** @return array<string, mixed> */
	private function tasksBlock(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd): array {
		$port = $this->sources->tasks();
		if ($port === null) {
			return ['available' => false];
		}
		$raw = $this->safeRead('tasks', static fn (): ?array => $port->due($userId, $dayStart, $dayEnd, self::MAX_TASKS));
		if ($raw === null) {
			return ['available' => false];
		}
		$tasks = [];
		foreach (array_slice((array)($raw['tasks'] ?? []), 0, self::MAX_TASKS) as $row) {
			if (!is_array($row)) {
				continue;
			}
			$tasks[] = [
				'summary' => MyDaySanitizer::text((string)($row['summary'] ?? ''), MyDaySanitizer::MAX_TITLE),
				'due' => (string)($row['due'] ?? ''),
				'allDay' => ($row['allDay'] ?? false) === true,
				'overdue' => ($row['overdue'] ?? false) === true,
				'priority' => (int)($row['priority'] ?? 0),
				'calendarName' => MyDaySanitizer::text((string)($row['calendarName'] ?? ''), MyDaySanitizer::MAX_NAME),
			];
		}
		return [
			'available' => true,
			'overdueCount' => (int)($raw['overdueCount'] ?? 0),
			'todayCount' => (int)($raw['todayCount'] ?? 0),
			'scannedCount' => (int)($raw['scannedCount'] ?? 0),
			'scanLimited' => ($raw['scanLimited'] ?? $raw['truncated'] ?? false) === true,
			'tasks' => $tasks,
			'truncated' => ($raw['truncated'] ?? false) === true,
		];
	}

	/** @return array<string, mixed> */
	private function mailBlock(string $userId, DateTimeZone $zone): array {
		$port = $this->sources->mail();
		if ($port === null) {
			return ['available' => false];
		}
		$raw = $this->safeRead('mail', static fn (): ?array => $port->unread($userId, $zone, self::MAX_MAIL));
		if ($raw === null) {
			return ['available' => false];
		}
		$messages = [];
		foreach (array_slice((array)($raw['messages'] ?? []), 0, self::MAX_MAIL) as $row) {
			if (!is_array($row)) {
				continue;
			}
			$messages[] = [
				'sender' => MyDaySanitizer::text((string)($row['sender'] ?? ''), MyDaySanitizer::MAX_NAME),
				'subject' => MyDaySanitizer::text((string)($row['subject'] ?? ''), MyDaySanitizer::MAX_TITLE),
				'date' => (string)($row['date'] ?? ''),
			];
		}
		return [
			'available' => true,
			'unreadCount' => isset($raw['unreadCount']) && is_int($raw['unreadCount']) ? $raw['unreadCount'] : null,
			'countExact' => ($raw['countExact'] ?? false) === true,
			'messagesPartial' => ($raw['messagesPartial'] ?? false) === true,
			'messages' => $messages,
			'truncated' => ($raw['truncated'] ?? false) === true,
		];
	}

	/** @return array<string, mixed> */
	private function talkBlock(string $userId): array {
		$port = $this->sources->talk();
		if ($port === null) {
			return ['available' => false];
		}
		$raw = $this->safeRead('talk', static fn (): ?array => $port->unread($userId, self::MAX_TALK));
		if ($raw === null) {
			return ['available' => false];
		}
		$conversations = [];
		foreach (array_slice((array)($raw['conversations'] ?? []), 0, self::MAX_TALK) as $row) {
			if (!is_array($row)) {
				continue;
			}
			$conversations[] = [
				'roomName' => MyDaySanitizer::text((string)($row['roomName'] ?? ''), MyDaySanitizer::MAX_NAME),
				'unreadCount' => (int)($row['unreadCount'] ?? 0),
				'mentions' => (int)($row['mentions'] ?? 0),
				'inspected' => ($row['inspected'] ?? false) === true,
				'author' => MyDaySanitizer::optional(isset($row['author']) && is_string($row['author']) ? $row['author'] : null, MyDaySanitizer::MAX_NAME),
				'preview' => MyDaySanitizer::optional(isset($row['preview']) && is_string($row['preview']) ? $row['preview'] : null, multiline: true),
			];
		}
		return [
			'available' => true,
			'unreadConversations' => (int)($raw['unreadConversations'] ?? count($conversations)),
			'conversationsExact' => ($raw['conversationsExact'] ?? false) === true,
			'mentionCount' => (int)($raw['mentionCount'] ?? 0),
			'mentionScanLimited' => ($raw['mentionScanLimited'] ?? false) === true,
			'conversations' => $conversations,
			'truncated' => ($raw['truncated'] ?? false) === true,
		];
	}

	/**
	 * Runs one source block: GrantUnknown marks the block unavailable, PolicyUnavailable propagates (503), and any
	 * unexpected failure is logged without user data and degrades only that block.
	 *
	 * @param \Closure(): (?array<string, mixed>) $read
	 * @return array<string, mixed>|null
	 */
	private function safeRead(string $block, \Closure $read): ?array {
		try {
			return $read();
		} catch (GrantUnknown) {
			return null;
		} catch (PolicyUnavailable $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->logger->warning('MCP my day block failed: {block}: {exception_detail}', [
				'app' => 'mcp',
				'block' => $block,
				'exception_detail' => ToolRegistry::loggable($e),
			]);
			return null;
		}
	}
}
