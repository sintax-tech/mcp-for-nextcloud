<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\Files\Storage\IStorage;
use OCP\Share\IShare;

/** Models the getShare() method forwarded by the native storage wrapper. */
interface FakeWrappedShareStorage extends IStorage {
	public function getShare(): ?IShare;
}
