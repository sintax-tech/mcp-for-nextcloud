<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Talk\Exceptions;

/**
 * Test-only shape of the exception Talk 24.0.6 and 25.0.6 throw from ParticipantService::getParticipant() when the account takes no part in the room.
 * It is loaded explicitly by the tests that need it, never by the autoloader.
 */
class ParticipantNotFoundException extends \OutOfBoundsException {
}
