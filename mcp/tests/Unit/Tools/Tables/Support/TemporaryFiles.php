<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCP\ITempManager;

/** Temporary files in the folder of the system, remembered so a test can tell that they are gone. */
final class TemporaryFiles implements ITempManager {
	/** @var list<string> every file handed out */
	public array $given = [];
	/** The server has no room for another one. */
	public bool $full = false;

	/** {@inheritDoc} */
	public function getTemporaryFile(string $postFix = ''): string|false {
		return $this->full ? false : $this->given[] = sys_get_temp_dir() . '/mcp-sheet-' . bin2hex(random_bytes(6)) . $postFix;
	}

	/** {@inheritDoc} */
	public function getTemporaryFolder(string $postFix = ''): string|false {
		return false;
	}

	/** {@inheritDoc} */
	public function clean(): void {
	}

	/** {@inheritDoc} */
	public function cleanOld(): void {
	}

	/** {@inheritDoc} */
	public function getTempBaseDir(): string {
		return sys_get_temp_dir();
	}
}
