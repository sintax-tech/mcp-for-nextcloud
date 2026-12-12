<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Platform\Dav\Calendar;
use OCP\IUserManager;

/** Suggests only calendars that the full internal guest list can already see. */
final class SharingSuggestions {
	/** @param SharedCalendarFinder $sharedCalendars Native shared-calendar candidates. @param IUserManager $users Display names of visible calendar owners. */
	public function __construct(private SharedCalendarFinder $sharedCalendars, private IUserManager $users) {}

	/** @param Calendar $calendar Proposed collection. @param string $userId Actor. @param list<array<string,mixed>> $guests Classified guests. @return array{array,array,?array} Warnings, candidates and optional suggestion. */
	public function find(Calendar $calendar, string $userId, array $guests): array {
		$guests = array_values(array_filter($guests, static fn (array $guest): bool => ($guest['kind'] ?? '') !== 'external'));
		if ($guests === []) { return [[], [], null]; }
		$candidates = $this->sharedCalendars->candidates($userId, array_column($guests, 'uid'));
		foreach ($candidates as $candidate) {
			if ($candidate['path'] === $calendar->path) {
				return [[], [], null];
			}
		}
		// The owner is named only when the calendar is somebody else's; the path stays for the model to repeat the call.
		$list = array_map(function (array $c) use ($userId): array {
			$item = ['path' => $c['path'], 'name' => VisibleText::markControls($c['name'])] + VisibleText::displayPath($c['path']);
			if ($c['ownerId'] !== $userId) {
				$item['owner'] = VisibleText::markControls($this->users->get($c['ownerId'])?->getDisplayName() ?: $c['ownerId']);
			}
			return $item;
		}, $candidates);
		$suggested = count($list) === 1 ? ['path' => $list[0]['path'], 'name' => $list[0]['name']] : null;
		$names = implode(', ', array_column($guests, 'displayName'));
		$message = CalendarMessages::calendarNotShared($calendar->name, $names, $suggested['name'] ?? null, count($list) > 1);
		return [[['type' => 'calendarNotShared', 'message' => $message]], $list, $suggested];
	}
}
