<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Fixes the libc timezone used by libzip's DOS dates for the archived bytes and receipt hashes. */
trait OfficeZipTimezone {
	/** TZ before the test, false when it was unset. */
	private string|false $previousZipTimezone;

	/** @return void Uses the timezone in which the Office effect goldens were captured. */
	#[Before]
	protected function setOfficeZipTimezone(): void {
		$this->previousZipTimezone = getenv('TZ');
		putenv('TZ=America/Sao_Paulo');
	}

	/** @return void Restores the caller's timezone for the rest of the suite. */
	#[After]
	protected function restoreOfficeZipTimezone(): void {
		putenv($this->previousZipTimezone === false ? 'TZ' : 'TZ=' . $this->previousZipTimezone);
	}
}
