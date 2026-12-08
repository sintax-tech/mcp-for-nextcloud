<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Office\Docx\DocxEditAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
/** Both independent grants are mandatory. */
final class DocxEditAccessTest extends TestCase {
	/** @return void */
	public function testEachMissingGrantRefuses(): void {
		foreach ([[false, true], [true, false], [false, false]] as [$office, $edit]) {
			$policy = $this->createMock(GrantPolicy::class);
			$policy->method('granted')->willReturnCallback(static fn ($uid, $module, $operation) => $operation === 'office_edit' ? $office : $edit);
			try { (new DocxEditAccess($policy))->require('actor'); self::fail('Missing grant accepted'); } catch (ToolFailure $e) { self::assertStringContainsString('files.edit', $e->getMessage()); }
		}
	}
	/** @return void */
	public function testBothGrantsPass(): void {
		$policy = $this->createMock(GrantPolicy::class); $policy->expects(self::exactly(2))->method('granted')->willReturn(true);
		(new DocxEditAccess($policy))->require('actor');
	}
}
