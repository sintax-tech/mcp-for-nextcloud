<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Presentation;

use DateTimeZone;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Tasks\Composing\TaskData;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCP\AppFramework\Utility\ITimeFactory;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime as DavDateTime;
use Throwable;

/** Projects the same admitted tasks as the JSON response into a list or detail card. */
final class TasksView {
	private const KEY = 'tasksView';
	private const ITEM_FIELDS = ['uid' => true, 'summary' => true, 'due' => true, 'priority' => true, 'status' => true, 'recurring' => true];
	private const DESCRIPTION_MAX = 2000;

	/** @param UserTimezone $zones effective account timezone
	 * @param ITimeFactory $clock testable current time for civil-day grouping
	 * @param TaskData $tasks resolves the same task master used for the text result */
	public function __construct(private UserTimezone $zones, private ITimeFactory $clock, private TaskData $tasks) {}

	/** @param bool $navigation whether the view may call this read to paginate
	 * @return ToolUi shared card association for a Tasks read */
	public static function ui(bool $navigation = false): ToolUi {
		return new ToolUi(ChatAppResources::TASKS_URI, $navigation ? ['model', 'app'] : ['model'], resultKey: self::KEY);
	}

	/** @param array<string,mixed> $item fields already admitted to the text response
	 * @param VCalendar $parsed the parsed object that supplied those fields
	 * @return array<string,mixed> admitted row, with a display-only flag for floating DATE-TIME */
	public function row(array $item, VCalendar $parsed): array {
		$due = $this->tasks->master($parsed)->DUE;
		return array_intersect_key($item, self::ITEM_FIELDS)
			+ ['dueFloating' => $due instanceof DavDateTime && $due->hasTime() && $due->isFloating()];
	}

	/** @param array{tasks:list<array<string,mixed>>,hasMore:bool,nextOffset:?int,note?:string} $page admitted task page
	 * @param Calendar $list resolved task calendar
	 * @param string $actor authenticated account
	 * @param array<string,mixed> $query listing arguments including the effective offset and limit
	 * @param list<array<string,mixed>> $rows projected rows for this page only
	 * @return array<string,mixed> original result plus the list card */
	public function listing(array $page, Calendar $list, string $actor, array $query, array $rows): array {
		$pagination = array_intersect_key($query, ['limit' => true, 'offset' => true])
			+ ['hasMore' => $page['hasMore'], 'nextOffset' => $page['nextOffset']];
		$view = $this->view('list', $list, $actor, $rows);
		$view['page'] = $pagination;
		$view['filters'] = ['includeCompleted' => ($query['include_completed'] ?? false) === true]
			+ array_intersect_key($query, ['parent' => true, 'category' => true]);
		return ToolResult::json($page) + ['structuredContent' => [self::KEY => $view]];
	}

	/** @param array<string,mixed> $item admitted task detail
	 * @param Calendar $list resolved task calendar
	 * @param string $actor authenticated account
	 * @param VCalendar $parsed the parsed task used for the detail read
	 * @return array<string,mixed> original result plus the detail card */
	public function detail(array $item, Calendar $list, string $actor, VCalendar $parsed): array {
		$text = (string)($item['description'] ?? '');
		$row = $this->row($item, $parsed) + [
			'description' => mb_strlen($text) > self::DESCRIPTION_MAX ? mb_substr($text, 0, self::DESCRIPTION_MAX) . '…' : $text,
		];
		return ToolResult::json($item) + ['structuredContent' => [self::KEY => $this->view('detail', $list, $actor, [$row])]];
	}

	/** @param 'list'|'detail' $mode kind of card to display
	 * @param Calendar $list resolved task calendar
	 * @param string $actor authenticated account
	 * @param list<array<string,mixed>> $items visible task rows
	 * @return array<string,mixed> account-local view and references to admitted items */
	private function view(string $mode, Calendar $list, string $actor, array $items): array {
		try {
			$zone = $this->zones->forUser($actor);
		} catch (Throwable) {
			$zone = new DateTimeZone('UTC');
		}
		return [
			'mode' => $mode,
			'timeZone' => $zone->getName(),
			'today' => $this->clock->now()->setTimezone($zone)->format('Y-m-d'),
			'list' => ['path' => $list->path, 'name' => $list->name],
			'items' => $items,
		];
	}
}
