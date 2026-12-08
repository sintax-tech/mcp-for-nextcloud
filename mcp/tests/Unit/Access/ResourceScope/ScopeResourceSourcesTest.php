<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\ScopeResourceSource;
use OCA\Mcp\Access\ResourceScope\ScopeResourceSources;
use PHPUnit\Framework\TestCase;

/** SC-0: the native enumeration port of each scope family. A family without a source fails closed, never empty. */
final class ScopeResourceSourcesTest extends TestCase {
	public function testEachRegisteredFamilyResolvesToItsOwnSource(): void {
		$files = $this->createMock(ScopeResourceSource::class);
		$calendars = $this->createMock(ScopeResourceSource::class);
		$sources = new ScopeResourceSources(['files' => $files, 'calendar' => $calendars, 'tasks' => $calendars]);

		$this->assertSame($files, $sources->for('files'));
		$this->assertSame($calendars, $sources->for('calendar'));
		$this->assertSame($calendars, $sources->for('tasks'));
	}

	public function testARegisteredFamilyWithoutASourceFailsClosed(): void {
		$sources = new ScopeResourceSources(['files' => $this->createMock(ScopeResourceSource::class)]);
		$this->expectException(InvalidArgumentException::class);
		$sources->for('calendar');
	}

	public function testAnUnknownFamilyIsNeverResolved(): void {
		$sources = new ScopeResourceSources(['files' => $this->createMock(ScopeResourceSource::class)]);
		$this->expectException(InvalidArgumentException::class);
		$sources->for('contacts');
	}

	public function testASourceForAnUnknownFamilyIsRefusedAtConstruction(): void {
		// A binding for a family ScopeFamilies does not know would be a silently dead port: refused up front.
		$this->expectException(InvalidArgumentException::class);
		new ScopeResourceSources(['files' => $this->createMock(ScopeResourceSource::class), 'contacts' => $this->createMock(ScopeResourceSource::class)]);
	}
}
