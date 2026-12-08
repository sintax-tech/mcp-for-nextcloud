<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;

/**
 * What the session owner marks for their own MCP clients (UI-SC contract v2, agreed with EX-2a/b/c): a card, an event
 * series or one occurrence. A value without I/O: it refuses administrative identities, but it is not authorization;
 * the service compares the actor with the enabled session on every mark, unmark, undo and status. An event or an
 * occurrence carries the exact native selection it was picked from (collection, object, UID, window, RID): mark() and
 * status() require it, to revalidate the item natively before the policy snapshot without a global search (coordinator
 * decision of 01/12/2026). Only key() ignores it. The selection stays optional here so that a value can be built and
 * compared, but a target without it is refused by both operations.
 */
final readonly class PersonalMarkTarget {
	public const CARD = 'card';
	public const EVENT = 'event';
	public const OCCURRENCE = 'occurrence';

	/**
	 * @param string $kind one of CARD, EVENT, OCCURRENCE
	 * @param string|null $cardId canonical card id for CARD
	 * @param EventExclusionIdentity|null $event personal identity for EVENT
	 * @param OccurrenceExclusionIdentity|null $occurrence identity over a personal event for OCCURRENCE
	 * @param PersonalEventSelection|PersonalOccurrenceSelection|null $selection native selection of an EVENT or OCCURRENCE
	 */
	private function __construct(public string $kind, public ?string $cardId, public ?EventExclusionIdentity $event,
		public ?OccurrenceExclusionIdentity $occurrence, public PersonalEventSelection|PersonalOccurrenceSelection|null $selection = null) {}

	/**
	 * @param string $cardId positive canonical decimal card id, without leading zeros or overflow
	 * @throws InvalidArgumentException for any other id
	 */
	public static function card(string $cardId): self {
		if (!(new DecimalIdentity())->accepts($cardId)) {
			throw new InvalidArgumentException('Invalid mark');
		}
		return new self(self::CARD, $cardId, null, null);
	}

	/**
	 * @param EventExclusionIdentity $identity EventExclusionIdentity::personal(actor, uid) only
	 * @param PersonalEventSelection|null $selection the exact native selection, required by mark() and status(); same UID
	 * @throws InvalidArgumentException for an administrative identity or a selection of another UID
	 */
	public static function event(EventExclusionIdentity $identity, ?PersonalEventSelection $selection = null): self {
		self::personal($identity);
		if ($selection !== null && $selection->uid !== $identity->uid) {
			throw new InvalidArgumentException('Invalid mark');
		}
		return new self(self::EVENT, null, $identity, null, $selection);
	}

	/**
	 * @param OccurrenceExclusionIdentity $identity occurrence of a personal event identity, with its original RID
	 * @param PersonalOccurrenceSelection|null $selection the exact native selection, required by mark() and status(); same UID and RID
	 * @throws InvalidArgumentException for an occurrence of an administrative identity or a selection of another item
	 */
	public static function occurrence(OccurrenceExclusionIdentity $identity, ?PersonalOccurrenceSelection $selection = null): self {
		self::personal($identity->event);
		if ($selection !== null && ($selection->event->uid !== $identity->event->uid || $selection->rid->key() !== $identity->rid->key())) {
			throw new InvalidArgumentException('Invalid mark');
		}
		return new self(self::OCCURRENCE, null, null, $identity, $selection);
	}

	/** @return string stable key of this target, used by PersonalMarks::status() results; ignores the selection; never shown to an administrator */
	public function key(): string {
		return match ($this->kind) {
			self::CARD => 'deck.card:' . $this->cardId,
			self::EVENT => (string)$this->event?->key(),
			default => (string)$this->occurrence?->key(),
		};
	}

	/** @throws InvalidArgumentException unless the identity is a personal one */
	private static function personal(EventExclusionIdentity $identity): void {
		if ($identity->kind !== EventExclusionIdentity::PERSONAL) {
			throw new InvalidArgumentException('Invalid mark');
		}
	}
}
