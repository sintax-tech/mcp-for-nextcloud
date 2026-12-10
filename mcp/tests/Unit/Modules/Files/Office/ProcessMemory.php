<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

/** Resident peak of the PHP worker, including allocations made outside PHP by libxml and libzip. */
final class ProcessMemory {
	/** @return int Peak resident memory in bytes since the worker started. */
	public static function peak(): int {
		if (PHP_OS_FAMILY !== 'Linux') {
			return getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
		}

		// Linux ru_maxrss can retain the address space inherited from PHPUnit before the worker's exec().
		$status = file_get_contents('/proc/self/status');
		if ($status === false || preg_match('/^VmHWM:\s+(\d+)\s+kB$/m', $status, $match) !== 1) {
			throw new \RuntimeException('Could not read the Linux worker resident memory peak.');
		}
		return (int)$match[1] * 1024;
	}
}
