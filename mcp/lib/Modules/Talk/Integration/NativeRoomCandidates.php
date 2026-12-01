<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Modules\Talk\Reading\RoomCandidates;

/** Pure native candidate source, deliberately separate from list projection. */
final class NativeRoomCandidates implements RoomCandidates {
	/** @param TalkServices $services per-user optional native Talk services */
	public function __construct(private TalkServices $services) {}
	/** {@inheritDoc} */
	public function forUser(string $actor): iterable { return $this->services->manager($actor)->getRoomsForUser($actor); }
}
