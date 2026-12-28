<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);


namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCA\Mcp\Modules\Files\FilesToolCatalog;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use PHPUnit\Framework\TestCase;

/** The three tools reuse the grants of files_upload, files_replace and files_read, with no extra condition. */
final class TransferCatalogTest extends TestCase {
	/** @return void existing operations, honest annotations and the approved catalog additions */
	public function testToolsReuseExistingGrants(): void {
		require_once __DIR__ . '/../../../../Integration/Compat/LegacyCatalogContract.php';
		$tools = [];
		foreach (FilesToolCatalog::TOOLS as $tool) {
			$definition = $tool::definition();
			$tools[$definition->name] = $definition;
		}
		foreach (LegacyCatalogContract::FILES_TOOLS_1_8_0 as $name => $operation) {
			self::assertSame(['files', $operation, [], []], [$tools[$name]->module, $tools[$name]->operation, $tools[$name]->requires, $tools[$name]->grantAllOf]);
			$hints = ToolPresentation::annotations($name, $operation, $tools[$name]->destructiveHint);
			self::assertSame([$operation === 'read', $operation === 'edit', false], [$hints['readOnlyHint'], $hints['destructiveHint'], $hints['openWorldHint']], $name);
		}
	}
}
