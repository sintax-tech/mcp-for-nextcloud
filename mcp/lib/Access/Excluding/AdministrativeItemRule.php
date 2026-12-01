<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;

/**
 * An administrative item rule to add (UI-SC contract v2, agreed with EX-2a/b/c): a card id, a typed administrative event
 * identity, or the opaque protection reference an owner generated for one occurrence. Nothing is looked up by title,
 * no calendar of another user is opened, and a personal mark is never promoted to an administrative rule.
 */
final readonly class AdministrativeItemRule {
	public const CARD = 'card';
	public const EVENT = 'event';
	public const OCCURRENCE = 'occurrence';

	/** Longest occurrence protection reference, in bytes. */
	public const MAX_REFERENCE = 128;

	/**
	 * @param string $kind one of CARD, EVENT, OCCURRENCE
	 * @param string|null $cardId canonical card id for CARD
	 * @param EventExclusionIdentity|null $event administrative identity for EVENT
	 * @param string|null $reference owner's occurrence protection reference for OCCURRENCE
	 */
	private function __construct(public string $kind, public ?string $cardId, public ?EventExclusionIdentity $event, public ?string $reference) {}

	/**
	 * @param string $cardId positive canonical decimal card id supplied by the owner
	 * @throws InvalidArgumentException for any other id
	 */
	public static function card(string $cardId): self {
		if (!(new DecimalIdentity())->accepts($cardId)) {
			throw new InvalidArgumentException('Invalid rule');
		}
		return new self(self::CARD, $cardId, null, null);
	}

	/**
	 * @param EventExclusionIdentity $identity EventExclusionIdentity::administrative(...) only
	 * @throws InvalidArgumentException for a personal identity
	 */
	public static function event(EventExclusionIdentity $identity): self {
		if ($identity->kind === EventExclusionIdentity::PERSONAL) {
			throw new InvalidArgumentException('Invalid rule');
		}
		return new self(self::EVENT, null, $identity, null);
	}

	/**
	 * The reference an owner generated explicitly for one occurrence: single use, consumed when applied, with the EX-1
	 * receipt lifetime and revocable by the owner. Its shape is checked here; whether it exists is the directory's to
	 * answer, generically for unknown, expired or used references.
	 *
	 * @param string $reference opaque reference, distinct from any mark or receipt id
	 * @throws InvalidArgumentException for an empty, oversized or non-printable reference
	 */
	public static function occurrenceFromReference(string $reference): self {
		if ($reference === '' || strlen($reference) > self::MAX_REFERENCE || preg_match('/^[\x21-\x7E]+$/D', $reference) !== 1) {
			throw new InvalidArgumentException('Invalid rule');
		}
		return new self(self::OCCURRENCE, null, null, $reference);
	}
}
