<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\OAuth\Tokens\AccessTokenAuthenticator;
use OCA\Mcp\Platform\Backups\BackupLocation;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Checks the existing upgrade contract without adding a test identity. */
final class ReleaseUpgradeProof {
	/** @return void Asserts preservation of the real baseline checkpoint. */
	public static function assertPreserved(): void {
		$before = UpgradeBaseline::forRelease();
		$version = $before['baseline'];
		Assert::assertNotEmpty(getenv('MCP_IT_EXPECTED_VERSION'));
		Assert::assertSame(getenv('MCP_IT_EXPECTED_VERSION'), Server::get(IAppConfig::class)->getValueString('mcp', 'installed_version'));
		Assert::assertSame($before['snapshot'], ReleaseUpgradeProbe::snapshot(false, $version));
		Assert::assertGreaterThan(0, $before['snapshot']['rows']['preferences']['count']);
		Assert::assertSame(1, $before['snapshot']['rows']['mcp_oauth_tokens']['count']);
		if ($version !== '1.2.0') {
			Assert::assertGreaterThanOrEqual(1, $before['snapshot']['receipts']['count']);
		}
		$credentialPath = (string)getenv('MCP_IT_LEGACY') . ($version === '1.2.0' ? '' : '.release.json');
		$credential = json_decode((string)file_get_contents($credentialPath), true, 512, JSON_THROW_ON_ERROR);
		Assert::assertSame($version, $credential['baseline']);
		$user = Server::get(AccessTokenAuthenticator::class)->authenticate('Bearer ' . $credential['token'], ReleaseUpgradeProbe::RESOURCE);
		Assert::assertSame(ReleaseUpgradeProbe::UID, $user?->getUID(), 'Baseline OAuth credential must still authenticate');
		// 1.6.0 (NS-57): an account the baseline saved never acquires notifications.send through the upgrade.
		$policy = Server::get(GrantPolicy::class);
		Assert::assertFalse($policy->granted(ReleaseUpgradeProbe::UID, 'notifications', 'send'));
		Assert::assertFalse($policy->forUsers([ReleaseUpgradeProbe::UID])[ReleaseUpgradeProbe::UID]['grants']['notifications']['send']);
		Assert::assertSame($before['snapshot'], ReleaseUpgradeProbe::snapshot(false, $version), 'reading the new grant wrote nothing');
		Assert::assertSame(BackupLocation::defaults(), Server::get(BackupLocation::class)->current());
		Assert::assertTrue(BackupLocation::contains('/' . ReleaseUpgradeProbe::BACKUP, Server::get(BackupLocation::class)));
		if ($version === '1.5.0') {
			self::assertMailFold($policy);
		}
	}

	/** @param GrantPolicy $policy Effective access from the upgraded installation. @return void */
	private static function assertMailFold(GrantPolicy $policy): void {
		$config = Server::get(IConfig::class);
		$uid = ReleaseUpgradeFixture::MAIL_UID;
		Assert::assertContains('1.6.0-mail', GrantFoldGate::applied($config) ?? []);
		foreach (['read' => '1', 'read_attachments' => '1', 'save_attachments' => '0', 'draft' => '0', 'send' => '1', 'flags' => '1'] as $operation => $raw) {
			Assert::assertSame($raw, $config->getUserValue($uid, 'mcp', 'grant_mail_' . $operation, 'missing'));
			Assert::assertSame($raw === '1', $policy->granted($uid, 'mail', $operation));
		}
		foreach (['messages', 'attachments', 'save', 'attach_files', 'reply'] as $absorbed) {
			Assert::assertSame('missing', $config->getUserValue($uid, 'mcp', 'grant_mail_' . $absorbed, 'missing'));
		}
		Assert::assertFalse($policy->granted(ReleaseUpgradeProbe::UID, 'mail', 'read'));
		$items = Server::get(ReviewNoticeStore::class)->get(GrantFoldRunner::NOTICE)['items'] ?? [];
		Assert::assertContains([
			'scope' => 'default', 'subject' => null, 'module' => 'mail', 'operation' => 'read',
			'change' => 'lost', 'note' => null, 'missing' => ['messages'], 'covered' => [],
		], $items);
		Assert::assertContains([
			'scope' => 'user', 'subject' => $uid, 'module' => 'mail', 'operation' => 'draft',
			'change' => 'lost', 'note' => null, 'missing' => ['attach_files'], 'covered' => [],
		], $items);
		$gid = ReleaseUpgradeFixture::MAIL_GROUP;
		$group = Server::get(GroupGrantsMapper::class)->forGroups([$gid])[0];
		Assert::assertSame(['read', 'read_attachments'], $group['grants']['mail']);
		Assert::assertArrayNotHasKey('unknownGrants', $group);
		$member = ReleaseUpgradeFixture::MAIL_GROUP_MEMBER;
		Assert::assertSame('missing', $config->getUserValue($member, 'mcp', 'grant_mail_read', 'missing'));
		Assert::assertTrue($policy->granted($member, 'mail', 'read'));
		Assert::assertTrue($policy->granted($member, 'mail', 'read_attachments'));
		Assert::assertFalse($policy->granted($member, 'mail', 'send'));
		Assert::assertContains([
			'scope' => 'group', 'subject' => $gid, 'module' => 'mail', 'operation' => 'send',
			'change' => 'lost', 'note' => null, 'missing' => ['reply'], 'covered' => [],
		], $items);
	}
}
