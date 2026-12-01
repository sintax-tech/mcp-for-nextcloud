<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Cards\{CardProtectionCommands, CardProtectionUndo};
use OCA\Mcp\Access\Excluding\Events\{EventRulePayload, EventRuleUndo};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\PolicyEventsMapper;
use Throwable;

/** Reads only the dispatch header; family undo retains payload, ownership, lifetime, use and CAS validation. */
final class FacadeReceipts {
	/** Uniform refusal before and after family dispatch; never identifies a receipt lifecycle state. */
	public const UNAVAILABLE = 'Protection receipt unavailable';
	/**
	 * @param PolicyEventsMapper $events Existing shared receipt store.
	 * @param CardProtectionUndo $cards Existing card receipt restoration.
	 * @param EventRuleUndo $calendar Existing Calendar restoration, without translating its generic refusals.
	 */
	public function __construct(private PolicyEventsMapper $events, private CardProtectionUndo $cards, private EventRuleUndo $calendar) {}

	/**
	 * @param string $actor Enabled session actor, already admitted by the calling facade.
	 * @param string $id Opaque receipt ID, never a caller-supplied revision.
	 * @param bool $admin Layer selected by the facade, never by an HTTP privilege flag.
	 * @return array{revision:string,receiptId:?string,changed:bool} Exact family result without private receipt changes.
	 * @throws InvalidArgumentException Uniform missing, foreign, audit, reference or wrong-action refusal.
	 * @throws PolicyUnavailable Indeterminate receipt storage.
	 */
	public function undo(string $actor, string $id, bool $admin): array {
		if (!PolicyEventsMapper::validId($id)) {
			throw new InvalidArgumentException(self::UNAVAILABLE);
		}
		try {
			$event = $this->events->find($id);
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable) {
			throw new PolicyUnavailable('Item protection receipt unavailable');
		}
		if ($event === null || $event['kind'] !== PolicyEventsMapper::KIND_RECEIPT || ($event['payload']['actor'] ?? null) !== $actor) {
			throw new InvalidArgumentException(self::UNAVAILABLE);
		}
		$action = $event['payload']['action'] ?? null;
		$cardAction = $admin ? CardProtectionCommands::ADMIN_UPDATE : CardProtectionCommands::PERSONAL_UPDATE;
		$eventAction = $admin ? EventRulePayload::ADMIN_UPDATE : EventRulePayload::PERSONAL_UPDATE;
		if ($action === $cardAction) {
			return $admin ? $this->cards->administrative($actor, $id) : $this->cards->personal($actor, $id);
		}
		if ($action !== $eventAction) {
			throw new InvalidArgumentException(self::UNAVAILABLE);
		}
		$revision = $event['payload']['revision'] ?? null;
		if (!is_string($revision) || preg_match('/^(0|[1-9][0-9]*)$/D', $revision) !== 1) {
			throw new PolicyUnavailable('Item protection receipt unavailable');
		}
		return $this->calendar->restore($id, $revision, $actor, $admin);
	}
}
