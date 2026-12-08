<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use InvalidArgumentException;

/**
 * The calendars (calendar family) and task lists (tasks family) a target user sees natively, from NativeCalendars by
 * the module's component (contracts B.4, F4). A flat family: no parent collection.
 */
final class CalendarScopeResources implements ScopeResourceSource {
	/** @param NativeCalendars $calendars Native calendar enumeration independent of MCP scope. */
	public function __construct(private NativeCalendars $calendars) {}

	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$visible = $this->byId($uid, $module);
		return array_values(array_filter($ids, static fn (string $id): bool => !isset($visible[$id])));
	}

	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		if ($parent !== null) {
			throw new InvalidArgumentException('Invalid request');
		}
		return ['items' => array_values($this->byId($uid, $module)), 'parent' => null];
	}

	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		return array_intersect_key($this->byId($uid, $module), array_flip($ids));
	}

	/**
	 * @param string $uid target user
	 * @param string $module calendar or tasks
	 * @return array<string, array{id:string, name:string, path:null, excluded:false}> the visible collections, by id
	 * @throws InvalidArgumentException for a module without a calendar component
	 */
	private function byId(string $uid, string $module): array {
		$component = array_search($module, NativeCalendars::MODULES, true);
		if ($component === false) {
			throw new InvalidArgumentException('Invalid scope module');
		}
		$items = [];
		foreach ($this->calendars->visible($uid, (string)$component) as $calendar) {
			$items[(string)$calendar->id] = ['id' => (string)$calendar->id, 'name' => $calendar->name, 'path' => null, 'excluded' => false];
		}
		return $items;
	}
}
