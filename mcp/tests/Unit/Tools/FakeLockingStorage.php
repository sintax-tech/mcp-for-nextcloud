<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;

/** Combined storage interface so FakeTree's storage mock satisfies both IStorage and ILockingStorage. */
interface FakeLockingStorage extends IStorage, ILockingStorage {
}
