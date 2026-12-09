<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Checks the outcome of the Files fold performed by the native upgrade. */
final class FilesFullUpgradeProof {
	/** @return void Asserts stored choices, effective access and the review notice against the old policies. */
	public static function assertMigrated(): void {
		$before = UpgradeBaseline::forVersion('1.5.0')['filesFull'];
		$config = Server::get(IConfig::class);
		$policy = Server::get(GrantPolicy::class);
		Assert::assertContains(FilesGrantFold::ID, GrantFoldGate::applied($config) ?? []);
		Assert::assertNotContains('files', Server::get(GrantFoldGate::class)->blocked());
		$expected = [
			FilesFullUpgradeFixture::FULL => ['0', '0'],
			FilesFullUpgradeFixture::CROSS => ['1', '0'],
			FilesFullUpgradeFixture::RC => ['0', '1'],
			FilesFullUpgradeFixture::MEMBER => ['absent', 'absent'],
			FilesFullUpgradeFixture::DENY => ['0', '0'],
			FilesFullUpgradeFixture::DEFAULT => ['absent', 'absent'],
		];
		Assert::assertSame('absent', $before[FilesFullUpgradeFixture::FULL]['stored']['move_across']);
		Assert::assertTrue($before[FilesFullUpgradeFixture::CROSS]['effective']['move_across']);
		Assert::assertSame('0', $before[FilesFullUpgradeFixture::DENY]['stored']['move_across']);
		Assert::assertSame('1', $before[FilesFullUpgradeFixture::RC]['stored']['import_url']);
		foreach ($expected as $uid => $stored) {
			$policy->within($uid, static function () use ($uid, $stored, $before, $config, $policy): void {
				foreach ($before[$uid]['effective'] as $operation => $allowed) {
					Assert::assertSame($allowed, $policy->granted($uid, 'files', $operation), "$uid/$operation");
				}
				Assert::assertSame($before[$uid]['stored']['import_url'] === '1', $policy->granted($uid, 'files', 'import_url'), $uid);
				foreach (['move_across', 'import_url'] as $index => $operation) {
					Assert::assertSame($stored[$index], $config->getUserValue($uid, 'mcp', 'grant_files_' . $operation, 'absent'), "$uid/$operation");
				}
			});
		}
		$groups = Server::get(GroupGrantsMapper::class)->forGroups([FilesFullUpgradeFixture::GROUP, FilesFullUpgradeFixture::CROSS_GROUP]);
		$grants = array_column($groups, 'grants', 'groupId');
		Assert::assertEqualsCanonicalizing(FilesFullUpgradeFixture::OLD_FULL, $grants[FilesFullUpgradeFixture::GROUP]['files']);
		Assert::assertSame(['move_across'], $grants[FilesFullUpgradeFixture::CROSS_GROUP]['files']);
		$notices = array_column(Server::get(ReviewNotices::class)->forAdmin(), null, 'id');
		$notice = $notices[FilesGrantFold::NOTICE];
		Assert::assertSame(5, $notice['total']);
		Assert::assertSame([
			FilesFullUpgradeFixture::GROUP => ['move_across', 'import_url'],
			FilesFullUpgradeFixture::CROSS => ['import_url'],
			FilesFullUpgradeFixture::DENY => ['import_url'],
			FilesFullUpgradeFixture::FULL => ['move_across', 'import_url'],
			FilesFullUpgradeFixture::RC => ['move_across'],
		], array_column($notice['items'], 'operations', 'subject'));
	}
}
