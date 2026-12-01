<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * One page of the owner's picker (UI-SC, N5): the native Deck or Calendar candidates of the session owner, each with
 * the two booleans the page needs (already marked by you, protected by the administrator) and nothing more about an
 * administrative rule. Without a board or calendar chosen, it lists the boards or calendars the session reads. An event
 * row is asked about with its exact native selection (calendar, object URI, UID, window), never by UID alone.
 */
final class PersonalPicker {
	/**
	 * @param PersonalCardCandidates $cards native Deck reading for the owner
	 * @param PersonalEventCandidates $events native Calendar reading for the owner
	 * @param PersonalMarks $marks booleans of the owner's marks and administrative protection
	 * @param MarkRequest $request the bounded request values
	 */
	public function __construct(private PersonalCardCandidates $cards, private PersonalEventCandidates $events, private PersonalMarks $marks,
		private MarkRequest $request) {}

	/**
	 * @param string $actorId session owner
	 * @param string $kind card or event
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
		throw new InvalidArgumentException('Invalid request');
	}

	/**
	 * @param array{items: list<array<string, mixed>>} $page native candidates
	 * @param callable(array<string, mixed>): PersonalMarkTarget $target target of one candidate
	 * @return array<string, mixed> the same page, each item with markedByYou and protectedByAdministrator
	 * @throws PolicyUnavailable when the status leaves a row out; never answered as false
	 */
	private function withStatus(string $actorId, array $page, callable $target): array {
		$targets = array_map($target, $page['items']);
		$status = $targets === [] ? [] : $this->marks->status($actorId, $targets);
		foreach ($page['items'] as $index => $item) {
			$flags = $status[$targets[$index]->key()] ?? throw new PolicyUnavailable('Incomplete status');
			$page['items'][$index] = $item + ['markedByYou' => (bool)$flags['markedByYou'], 'protectedByAdministrator' => (bool)$flags['protectedByAdministrator']];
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
