<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * One page of the owner's picker (UI-SC, N5): the native Deck or Calendar candidates of the session owner, each with
 * the two booleans the page needs (already marked by you, protected by the administrator) and nothing more about an
 * administrative rule. Without a board or calendar chosen, it lists the boards or calendars the session reads. An event
 * row is asked about with its exact native selection (calendar, object URI, UID, window), never by UID alone; the
 * occurrences of one chosen series come from its exact selection and leave with their recurrence id key only.
 */
final class PersonalPicker {
	/**
	 * @param PersonalCardCandidates $cards native Deck reading for the owner
	 * @param PersonalEventCandidates $events native Calendar reading for the owner
	 * @param PersonalOccurrenceCandidates $occurrences native occurrences of one series for the owner
	 * @param PersonalMarks $marks booleans of the owner's marks and administrative protection
	 * @param MarkRequest $request the bounded request values
	 * @return void No value is returned.
	 */
	public function __construct(private PersonalCardCandidates $cards, private PersonalEventCandidates $events,
		private PersonalOccurrenceCandidates $occurrences, private PersonalMarks $marks, private MarkRequest $request) {}

	/**
	 * @param string $actorId session owner
	 * @param string $kind card, event or occurrence
	 * @return array<string, mixed> collections ({items, nextCursor}) or candidates ({items with booleans, nextCursor|hasMore})
	 * @throws InvalidArgumentException for an unknown kind or values outside the bounds
	 */
	public function page(string $actorId, string $kind): array {
		if ($kind === PersonalMarkTarget::CARD) {
			if ($this->request->text('boardId') === '') {
				return $this->cards->boards($actorId, $this->cursor());
			}
			$page = $this->cards->page($actorId, $this->request->cardQuery());
			return $this->withStatus($actorId, $page, static fn (array $item): PersonalMarkTarget => PersonalMarkTarget::card((string)$item['cardId']));
		}
		if ($kind === PersonalMarkTarget::EVENT) {
			$calendar = $this->request->text('calendarUri');
			if ($calendar === '') {
				return $this->events->calendars($actorId, $this->cursor());
			}
			$query = $this->request->eventQuery();
			$page = $this->events->page($actorId, $calendar, $query);
			return $this->withStatus($actorId, $page, static fn (array $item): PersonalMarkTarget => PersonalMarkTarget::event(
				EventExclusionIdentity::personal($actorId, (string)$item['uid']),
				new PersonalEventSelection($calendar, (string)$item['objectUri'], (string)$item['uid'], $query)));
		}
		if ($kind === PersonalMarkTarget::OCCURRENCE) {
			$page = $this->occurrences->page($actorId, $this->request->eventSelection());
			return $this->withStatus($actorId, $page, static fn (array $item): PersonalMarkTarget => self::occurrence($actorId, $item['selection']),
				static fn (array $item): array => ['rid' => $item['selection']->rid->key(), 'title' => (string)$item['title'],
					'start' => (string)$item['start'], 'end' => (string)$item['end'], 'allDay' => (bool)$item['allDay']]);
		}
		throw new InvalidArgumentException('Invalid request');
	}

	/**
	 * @throws PolicyUnavailable when the port answers a row without a native occurrence selection
	 * @param string $actorId Admitted session owner.
	 * @param mixed $selection Argument for this focused occurrence operation.
	 * @return PersonalMarkTarget Result of this operation.
	 */
	private static function occurrence(string $actorId, mixed $selection): PersonalMarkTarget {
		if (!$selection instanceof PersonalOccurrenceSelection) {
			throw new PolicyUnavailable('Malformed occurrence');
		}
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal($actorId, $selection->event->uid), $selection->rid);
		return PersonalMarkTarget::occurrence($identity, $selection);
	}

	/**
	 * @param array{items: list<array<string, mixed>>} $page native candidates
	 * @param callable(array<string, mixed>): PersonalMarkTarget $target target of one candidate
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $present public shape of one candidate, as is when null
	 * @return array<string, mixed> the same page, each item with markedByYou and protectedByAdministrator
	 * @throws PolicyUnavailable when the status leaves a row out; never answered as false
	 * @param string $actorId Admitted session owner.
	 */
	private function withStatus(string $actorId, array $page, callable $target, ?callable $present = null): array {
		$targets = array_map($target, $page['items']);
		$status = $targets === [] ? [] : $this->marks->status($actorId, $targets);
		foreach ($page['items'] as $index => $item) {
			$flags = $status[$targets[$index]->key()] ?? throw new PolicyUnavailable('Incomplete status');
			$page['items'][$index] = ($present === null ? $item : $present($item)) + ['markedByYou' => (bool)$flags['markedByYou'], 'protectedByAdministrator' => (bool)$flags['protectedByAdministrator']];
		}
		return $page;
	}

	/** @return string|null the opaque cursor of the previous page, null for the first */
	private function cursor(): ?string {
		$cursor = $this->request->text('cursor');
		if ($cursor === '') {
			return null;
		}
		if (strlen($cursor) > 256 || preg_match('/^[\x21-\x7E]+$/D', $cursor) !== 1) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $cursor;
	}
}
