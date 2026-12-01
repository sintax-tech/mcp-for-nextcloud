<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Failures;

use RuntimeException;
use Throwable;

/**
 * A Talk call that changes the room of a file failed after it had started, so its effect may exist. In Talk 24.0.6
 * and 25.0.6 Manager::createRoom() inserts the room before it dispatches RoomCreatedEvent, and joinRoom() lets the
 * Files listener add the participant before it opens the session and dispatches UserJoinedRoomEvent: a failure after
 * either step leaves a room or a participant that was never handed back. The cause is kept only for the server log.
 */
final class FileRoomUncertainException extends RuntimeException {
	/**
	 * @param Throwable $previous the failure of the native call
	 */
	public function __construct(Throwable $previous) {
		parent::__construct('a Talk call on the room of a file failed after it started', 0, $previous);
	}
}
