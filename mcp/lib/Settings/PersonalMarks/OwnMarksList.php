<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * The owner's own marks for the personal page (UI-SC): the marks of the session owner, with each title read again
 * natively for that owner only (an event by the exact pointer kept with its mark). Internal identities (card id, UID,
 * RID, pointer) stay on the server; a mark whose item the owner can no longer open is shown as not found, without a
 * name. The list never says whether an administrator also
 * protects an item: without the native context it cannot be decided (coordinator decision of 01/12/2026). Nothing here
 * ever serves an administrative route.
 */
final class OwnMarksList {
	/**
	 * @param PersonalMarks $marks the owner's marks (EX-2 facade)
	 * @param PersonalCardCandidates $cards native Deck titles for the owner
	 * @param PersonalEventCandidates $events native Calendar titles of series marks for the owner
	 * @param PersonalOccurrenceCandidates $occurrences native Calendar titles of occurrence marks for the owner
	 * @return void No value is returned.
	 */
	public function __construct(private PersonalMarks $marks, private PersonalCardCandidates $cards, private PersonalEventCandidates $events,
		private PersonalOccurrenceCandidates $occurrences) {}

	/**
	 * @param string $actorId session owner
	 * @param int $page 1 to 10000
	 * @return array{revision:string, items: list<array{id:string, kind:string, createdAt:int, found:bool, title:?string, context:?string}>, page:int, pageSize:int, hasMore:bool}
	 */
	public function page(string $actorId, int $page): array {
		$listed = $this->marks->list($actorId, $page);
		$cardIds = array_values(array_unique(array_filter(array_column($listed['items'], 'cardId'))));
		$cards = $cardIds === [] ? [] : $this->cards->describe($actorId, $cardIds);
		$events = $this->events($actorId, $listed['items']);
		$items = array_map(static function (array $mark) use ($cards, $events): array {
			$native = isset($mark['cardId']) ? ($cards[$mark['cardId']] ?? null) : ($events[(string)$mark['id']] ?? null);
			return ['id' => (string)$mark['id'], 'kind' => (string)$mark['kind'], 'createdAt' => (int)$mark['createdAt'], 'found' => $native !== null,
				'title' => $native['title'] ?? null, 'context' => $native['boardTitle'] ?? $native['calendarName'] ?? null];
		}, $listed['items']);
		return ['revision' => (string)$listed['revision'], 'items' => $items, 'page' => (int)$listed['page'],
			'pageSize' => (int)$listed['pageSize'], 'hasMore' => (bool)$listed['hasMore']];
	}

	/**
	 * Native titles of the event and occurrence marks, read by the pointer kept with each mark: a series by its UID, an
	 * occurrence also by its original recurrence id, each through its own port.
	 *
	 * @param string $actorId session owner
	 * @param list<array<string, mixed>> $marks one page of the owner's marks
	 * @return array<string, array{title:string, calendarName?:string}> by mark id, only the available ones
	 * @throws PolicyUnavailable when a stored recurrence id cannot be read, or an answer is incomplete or malformed
	 */
	private function events(string $actorId, array $marks): array {
		[$series, $occurrences] = [[], []];
		foreach ($marks as $mark) {
			if (!isset($mark['uid'])) {
				continue;
			}
			$asked = ['uid' => (string)$mark['uid'], 'pointer' => $mark['pointer'] ?? null];
			if (!isset($mark['rid'])) {
				$series[(string)$mark['id']] = $asked;
				continue;
			}
			try {
				$occurrences[(string)$mark['id']] = $asked + ['rid' => RecurrenceKey::parse((string)$mark['rid'])];
			} catch (InvalidArgumentException) {
				throw new PolicyUnavailable('Unreadable recurrence id');
			}
		}
		return ($series === [] ? [] : self::available($series, $this->events->describe($actorId, $series)))
			+ ($occurrences === [] ? [] : self::available($occurrences, $this->occurrences->describe($actorId, $occurrences)));
	}

	/**
	 * @param array<string, mixed> $asked the entries asked, by mark id
	 * @param array<array-key, mixed> $described the port's answer
	 * @return array<string, array{title:string, calendarName?:string}> the available entries, by mark id
	 * @throws PolicyUnavailable when the answer does not have exactly the keys asked, or an entry is malformed
	 */
	private static function available(array $asked, array $described): array {
		$keys = array_map('strval', array_keys($described));
		if (count($described) !== count($asked) || array_diff($keys, array_map('strval', array_keys($asked))) !== []) {
			throw new PolicyUnavailable('Incomplete description');
		}
		$available = [];
		foreach ($described as $id => $entry) {
			$isAvailable = is_array($entry) ? ($entry['available'] ?? null) : null;
			if (!is_bool($isAvailable) || ($isAvailable && !is_string($entry['title'] ?? null))) {
				throw new PolicyUnavailable('Incomplete description');
			}
			if ($isAvailable) {
				$available[(string)$id] = $entry;
			}
		}
		return $available;
	}
}
