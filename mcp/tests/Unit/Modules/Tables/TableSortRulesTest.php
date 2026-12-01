<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\TableSortRules;
use PHPUnit\Framework\TestCase;

/** Saved table sorting exists only on the newer native metadata shape. */
final class TableSortRulesTest extends TestCase {
	public function testNativeSavedSortIsReadWithoutChangingItsRules(): void {
		$table = new class {
			public int $reads = 0;
			public function getSortArray(): array { $this->reads++; return [['columnId' => 12, 'mode' => 'DESC']]; }
		};
		$this->assertSame([['columnId' => 12, 'mode' => 'DESC']], TableSortRules::read($table));
		$this->assertSame(1, $table->reads);
	}
	public function testMinimumMetadataWithoutSavedSortingUsesNoRules(): void {
		$this->assertSame([], TableSortRules::read(TableScopeScene::table(1)));
	}
}
