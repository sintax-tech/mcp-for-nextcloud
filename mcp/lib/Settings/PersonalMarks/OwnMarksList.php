<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;

/**
 * The owner's own marks for the personal page (UI-SC): the marks of the session owner, with each title read again
 * natively for that owner only. Internal identities (card id, UID, RID) stay on the server; a mark whose item the
 * owner can no longer open is shown as not found, without a name. The list never says whether an administrator also
 * protects an item: without the native context it cannot be decided (coordinator decision of 01/12/2026). Nothing here
 * ever serves an administrative route.
 */
final class OwnMarksList {
	/**
	 * @param PersonalMarks $marks the owner's marks (EX-2 facade)
	 * @param PersonalCardCandidates $cards native Deck titles for the owner
	 * @param PersonalEventCandidates $events native Calendar titles for the owner
	 */
	public function __construct(private PersonalMarks $marks, private PersonalCardCandidates $cards, private PersonalEventCandidates $events) {}

	/**
	 * @param string $actorId session owner
	 * @param int $page 1 to 10000
	 * @return array{revision:string, items: list<array{id:string, kind:string, createdAt:int, found:bool, title:?string, context:?string}>, page:int, pageSize:int, hasMore:bool}
	 */
	public function page(string $actorId, int $page): array {
		$listed = $this->marks->list($actorId, $page);
		$cardIds = array_values(array_unique(array_filter(array_column($listed['items'], 'cardId'))));
		$uids = array_values(array_unique(array_filter(array_column($listed['items'], 'uid'))));
		$cards = $cardIds === [] ? [] : $this->cards->describe($actorId, $cardIds);
		$events = $uids === [] ? [] : $this->events->describe($actorId, $uids);
		$items = array_map(static function (array $mark) use ($cards, $events): array {
			$native = isset($mark['cardId']) ? ($cards[$mark['cardId']] ?? null) : (isset($mark['uid']) ? ($events[$mark['uid']] ?? null) : null);
			return ['id' => (string)$mark['id'], 'kind' => (string)$mark['kind'], 'createdAt' => (int)$mark['createdAt'], 'found' => $native !== null,
				'title' => $native['title'] ?? null, 'context' => $native['boardTitle'] ?? $native['calendarName'] ?? null];
		}, $listed['items']);
		return ['revision' => (string)$listed['revision'], 'items' => $items, 'page' => (int)$listed['page'],
			'pageSize' => (int)$listed['pageSize'], 'hasMore' => (bool)$listed['hasMore']];
	}
}
