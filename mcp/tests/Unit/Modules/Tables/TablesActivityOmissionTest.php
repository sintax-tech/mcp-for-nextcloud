<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Activity\Reading\ActivityObjectShapes;
use PHPUnit\Framework\TestCase;

/** Activity already omits the Tables producers' object-bearing rows; scope adds no new activity feature. */
final class TablesActivityOmissionTest extends TestCase {
	public function testAllFourNativeTablesObjectKindsStayOmitted(): void {
		$shapes = new ActivityObjectShapes();
		foreach (['tables_table', 'tables_view', 'tables_column', 'tables_row'] as $kind) {
			$this->assertFalse($shapes->metadataOnly(['app' => 'tables', 'object_type' => $kind, 'object_id' => 8]));
		}
	}
}
