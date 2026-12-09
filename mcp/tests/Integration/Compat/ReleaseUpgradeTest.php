<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\IConfig;
use OCP\Server;

/** The release upgrade retains real baseline data and its still-live credential. */
final class ReleaseUpgradeTest extends IntegrationTestCase {
	/** @return void compare the recognized release checkpoint before any later suite mutates policy or fixtures */
	public function testUpgradePreservesConfigurationGrantsCredentialAndLegacyBackup(): void {
		ReleaseUpgradeProof::assertPreserved();
	}
	/** @return void Validates the Calendar fold installed by Nextcloud's upgrade from the published 1.5.0. */
	public function testCalendarGrantFoldFromFifteen(): void {
		CalendarFoldUpgradeProof::assertMigrated();
	}

	/** @return void Checks the expanded Files Full policy after Nextcloud's native upgrade. */
	public function testFilesFullGrantFoldFromFifteen(): void {
		FilesFullUpgradeProof::assertMigrated();
	}

	/** @return void The fresh installation records the fold and both permissions start off. */
	public function testFreshFilesFullPresetAndDefaults(): void {
		if (getenv('MCP_IT_MODE') !== 'fresh') {
			self::markTestSkipped('The fresh installation step runs only in the fresh cell.');
		}
		$config = Server::get(IConfig::class);
		self::assertContains(FilesGrantFold::ID, GrantFoldGate::installedFresh($config) ?? []);
		self::assertContains(FilesGrantFold::ID, GrantFoldGate::applied($config) ?? []);
		self::assertNull(Server::get(ReviewNoticeStore::class)->get(FilesGrantFold::NOTICE));
		self::assertSame(GrantCatalog::CATALOG['files'], GrantCatalog::FILES_FULL);
		foreach (['move_across', 'import_url'] as $operation) {
			self::assertContains($operation, GrantCatalog::FILES_FULL);
			self::assertFalse(Server::get(GrantPolicy::class)->granted('admin', 'files', $operation));
		}
	}
}
