<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Talk\Exceptions;

/**
 * Test-only shape of the exception Talk 24.0.6 and 25.0.6 throw from Manager::getRoomByObject() when no room is bound
 * to the object. It is loaded explicitly by the tests that need it, never by the autoloader.
 */
class RoomNotFoundException extends \Exception {
}
