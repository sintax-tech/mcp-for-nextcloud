<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Collectives;

use OCA\Mcp\Modules\Collectives\CollectivesToolCatalog;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use PHPUnit\Framework\TestCase;

/** The attachment tool is a page edit with a separate Files-read gate for its source. */
final class AttachFileTest extends TestCase {
	/** @return void the new write uses the existing Collectives edit operation */
	public function testTheCatalogPublishesTheAttachmentToolUnderEdit(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$tools = [];
		foreach (CollectivesToolCatalog::TOOLS as $tool) {
			$definition = $tool::definition();
			$tools[$definition->name] = $definition;
		}
		foreach (LegacyCatalogContract::COLLECTIVES_TOOLS_1_7_2 as $name => $operation) {
			$this->assertArrayHasKey($name, $tools);
			$this->assertSame($operation, $tools[$name]->operation);
		}
	}
}
