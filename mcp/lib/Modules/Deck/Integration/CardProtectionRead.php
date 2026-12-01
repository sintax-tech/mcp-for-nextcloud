<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use Throwable;

/** Explicit batch facts; legacy native callers must resolve the mandatory port, never an empty fallback. */
final class CardProtectionRead {
	/** Pure per-operation helpers; instances cannot retain policy facts. */
	private function __construct() {}

	/** @param DeckServiceContext $services Injected native context. @param CardProtectionSnapshot|null $snapshot Caller batch.
	 * @return CardProtectionSnapshot Same provided facts or one fresh mandatory policy read, never retained here.
	 * @throws PolicyUnavailable Missing, wrong or unreadable port.
	 */
	public static function snapshot(DeckServiceContext $services, ?CardProtectionSnapshot $snapshot): CardProtectionSnapshot {
		if ($snapshot !== null) { return $snapshot; }
		try {
			$port = $services->get(CardProtections::class);
			if (!$port instanceof CardProtections) { throw new PolicyUnavailable(); }
			return $port->snapshot();
		} catch (Throwable) { throw new PolicyUnavailable('Deck item policy unavailable'); }
	}

	/** @param string $actor Exact caller. @param int $id Native identity. @param CardProtectionSnapshot $snapshot Valid batch.
	 * @return bool Whether the item is not denied; never grants native access.
	 */
	public static function allows(string $actor, int $id, CardProtectionSnapshot $snapshot): bool {
		return $id > 0 && !$snapshot->excludes($actor, (string)$id);
	}

	/** @param string $actor Exact caller. @param int $id Native identity. @param CardProtectionSnapshot $snapshot Valid batch.
	 * @return void Generic refusal without revealing the matched rule.
	 */
	public static function require(string $actor, int $id, CardProtectionSnapshot $snapshot): void {
		if (!self::allows($actor, $id, $snapshot)) { throw new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden()); }
	}
}
