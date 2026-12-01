<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Modules\Talk\Locating\DirectRoomLookup;
use OCA\Talk\Exceptions\RoomNotFoundException;

/** Manager::getOne2OneRoom reads the sorted account pair without filling or creating participants. */
final class NativeDirectRoomLookup implements DirectRoomLookup {
	/** @param TalkServices $services per-user optional native services */
	public function __construct(private TalkServices $services) {}
	/** {@inheritDoc} */
	public function token(string $actor, string $target): ?string {
		try { return (string)$this->services->manager($actor)->getOne2OneRoom($actor, $target)->getToken(); }
		catch (RoomNotFoundException) { return null; }
	}
}
